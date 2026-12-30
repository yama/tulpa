<?php

namespace App\Http\Requests;

use App\Actions\SubmitWorkReport;
use App\Actions\SubmitWorkReportWithFile;
use App\Actions\WorkReportFileLimit;
use App\Actions\WorkReportUpload;
use App\Exceptions\WorkReportFileMacroException;
use App\Exceptions\WorkReportFileNotStoredException;
use App\Models\Contract;
use App\Models\WorkReport;
use App\View\ReturnsToOwnScreen;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * 現場指定のファイルと、手で入れた合計で稼働報告を提出する入力（ExecPlan 022 U1。work-record-and-report-design.md「7」）。
 *
 * - 月の形（年月でなければ 404）と、提出してよい契約か（WorkReportPolicy::submit）は、欄の検査より先に見る
 * - 確かめるのは、欄の形・ファイルの大きさと種類・時間と分の範囲。種類は拡張子と中身で決め、申告された種類は見ない（WorkReportUpload）。
 *   マクロ付きの Excel には、保存し直し方を別の文で伝える（ExecPlan 025 U3）。
 *   合計の範囲と報告の規則は操作（SubmitWorkReportWithFile）が確かめる
 */
final class WorkReportFileRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 画面を開いた時点の記録と報告（SubmitWorkReport::openedKey()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_records';

    /** 受け付けない種類のときの文 */
    public const UNSUPPORTED = '受け付けるのは、PDF（.pdf）と Excel（.xlsx）だけです。Excel のパスワードは外してください。Excel（.xlsx）なのに受け付けられないときは、Excel で開いて保存し直すか、PDF にしてください。';

    /** PHP がファイルを受け取れなかった理由のうち、サーバーの側のもの（一時ディレクトリが無い・書けない・拡張機能が止めた） */
    private const SERVER_ERRORS = [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION];

    /** 時間と分の形（半角の数字だけ）。integer の規則は +1 や -0 を通すので、先に見る */
    private const DIGITS = 'regex:/\A[0-9]+\z/';

    private ?Contract $contract = null;

    private ?WorkReportUpload $upload = null;

    public function authorize(): Response
    {
        $this->month();

        return Gate::inspect('submit', [WorkReport::class, $this->contract()]);
    }

    /**
     * ルートの月の1日（年月の形でなければ 404）。形はコントローラーの monthOf() と同じにする（欄の検査はコントローラーより先に動くので、ここでも
     * 確かめる。食い違いは WorkReportFileSubmissionTest が見つける）
     */
    public function month(): CarbonImmutable
    {
        $month = $this->route('month');
        abort_unless(is_string($month) && preg_match('/\A[1-9]\d{3}-(0[1-9]|1[0-2])\z/', $month) === 1, 404);

        return CarbonImmutable::parse($month.'-01');
    }

    /**
     * ルートの契約（無ければ 404）。判定に使う列だけを読む
     */
    public function contract(): Contract
    {
        return $this->contract ??= Contract::query()->whereKey($this->route('contract'))->firstOrFail(['id', 'engineer_id', 'contract_party_type']);
    }

    /**
     * 時間と分の、半角の数字だけの値から先頭の 0 を除く（「00」「05」と入れる人がいて、integer の規則は先頭の 0 を通さない）。ほかの形は変えず、規則が拒否する
     */
    protected function prepareForValidation(): void
    {
        foreach (['hours', 'minutes'] as $field) {
            $value = $this->input($field);

            if (is_string($value) && preg_match('/\A0+[0-9]+\z/', $value) === 1) {
                $this->merge([$field => ltrim(substr($value, 0, -1), '0').substr($value, -1)]);
            }
        }
    }

    /**
     * @return array<string, list<string|Closure(string, mixed, Closure): void>>
     */
    public function rules(): array
    {
        return [
            // 差し戻された月では、前の提出がファイルなら、選ばずに送れる（前のファイルをそのまま使う。U4）
            'file' => ['bail', $this->hasPreviousFile() ? 'nullable' : 'required', 'file', 'max:'.app(WorkReportFileLimit::class)->kilobytes, function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    $this->upload = $value instanceof UploadedFile ? WorkReportUpload::check($value) : null;
                } catch (WorkReportFileMacroException $exception) {
                    $fail($exception->getMessage());

                    return;
                }

                if ($this->upload === null) {
                    $fail(self::UNSUPPORTED);
                }
            }],
            'hours' => ['bail', 'required', self::DIGITS, 'integer', 'max:'.SubmitWorkReportWithFile::maxHours($this->month())],
            'minutes' => ['bail', 'required', self::DIGITS, 'integer', 'max:59'],
        ];
    }

    /**
     * 種類を確かめたファイル（検査を通った後に呼ぶ）。選ばずに送ったときは null
     */
    public function upload(): ?WorkReportUpload
    {
        if ($this->upload === null && $this->file('file') !== null) {
            throw new LogicException('入力の検査を通る前に、ファイルを取り出した');
        }

        return $this->upload;
    }

    /**
     * 今の報告がファイルを指しているか。提出済みか、古い画面かは、操作がロックの中で確かめる
     */
    private function hasPreviousFile(): bool
    {
        return SubmitWorkReport::report($this->contract()->id, $this->month())?->work_report_file_id !== null;
    }

    /**
     * 手で入れた合計（分）
     */
    public function totalMinutes(): int
    {
        return $this->integer('hours') * 60 + $this->integer('minutes');
    }

    /**
     * 画面を開いた時点の記録と報告。欄が無いか文字列でなければ空文字（今の値と必ず違うので、操作が拒否する）
     */
    public function openedKey(): string
    {
        $value = $this->input(self::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $size = $this->oneFile();

        return [
            'file.required' => SubmitWorkReportWithFile::NO_FILE,
            'file.file' => $size,
            'file.uploaded' => $this->serverError() === null ? ':attributeを受け取れませんでした。'.$size : WorkReportFileNotStoredException::MESSAGE,
            'file.max' => ':attributeが大きすぎます。'.$size,
            'hours.regex' => ':attributeは半角の数字だけで入力してください。',
            'minutes.regex' => ':attributeは半角の数字だけで入力してください。',
        ];
    }

    /**
     * ほかの名前の欄に付けたファイルがあれば拒否する。file を選ばずに送れる月でも、黙って捨てずに伝えるよう、file の規則の外で数える
     * （何も選ばれていない欄は null で届く）
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $sent = count(array_filter(Arr::flatten($this->allFiles()), fn (mixed $file): bool => $file instanceof UploadedFile));

            if ($sent > ($this->file('file') instanceof UploadedFile ? 1 : 0)) {
                $validator->errors()->add('file', $this->oneFile());
            }
        }];
    }

    /**
     * サーバーの側の理由で受け取れなかったときは、理由の番号（PHP の UPLOAD_ERR_*）だけをログに残す（送られた名前は個人の情報を含みうるので残さない）
     */
    protected function failedValidation(Validator $validator): void
    {
        $error = $this->serverError();

        if ($error !== null) {
            Log::error('現場指定のファイルを PHP が受け取れなかった', ['upload_error' => $error]);
        }

        parent::failedValidation($validator);
    }

    /**
     * ファイルを受け取れなかった、サーバーの側の理由の番号（無ければ null）
     */
    private function serverError(): ?int
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile && in_array($file->getError(), self::SERVER_ERRORS, true) ? $file->getError() : null;
    }

    /**
     * 数と、実際に送れる大きさの上限の文
     */
    private function oneFile(): string
    {
        return '1つ '.app(WorkReportFileLimit::class)->label().' までのファイルを1つ選んでください。';
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'file' => '現場指定のファイル',
            'hours' => '報告の合計（時間）',
            'minutes' => '報告の合計（分）',
        ];
    }

    /**
     * 欄の誤りのときは、送り元の URL を見ずに入力の画面へ戻す
     */
    protected function getRedirectUrl(): string
    {
        return route('engineer.contracts.work-report-files.create', [$this->contract(), WorkRecordDisplay::monthValue($this->month())]);
    }
}
