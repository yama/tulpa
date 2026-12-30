<?php

namespace App\Http\Requests;

use App\Actions\EngineerLeadFileLimit;
use App\Actions\EngineerLeadUpload;
use App\Enums\RegistrationRefusal;
use App\Exceptions\EngineerLeadFileMacroException;
use App\Models\User;
use App\Services\EngineerRegistrationGuard;
use App\Services\EngineerRegistrationSettings;
use Closure;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * エンジニアの登録フォームの入力（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。
 *
 * - フォームが閉じていれば、入力を見る前に 404 にする
 * - 同じメールアドレスの登録があるかは調べず、伝えもしない
 * - content() が返す項目と、種類を確かめたファイル（upload()）のほかは、送られても保存しない
 * - ファイルは任意（ExecPlan 031 U3。同「6.13」）。受け取れないファイルがあれば、黙って捨てずに誤りにする
 */
final class EngineerRegistrationRequest extends FormRequest
{
    /** 人には見えない欄の名前。自動の送信が埋めたら受け付けない。ブラウザやパスワード管理ツールが本物の人の分を埋めないよう、自動入力の対象になる語（url・name など）を使わない */
    public const HIDDEN_FIELD = 'entry_check';

    /** 画面に示した利用目的の文（EngineerRegistrationSettings::purposeKey()）を送る隠し欄の名前 */
    public const PURPOSE_KEY = 'purpose_key';

    /** 欄に結び付かない誤りのキー */
    public const ERROR = 'registration';

    /** ファイルの欄の名前 */
    public const FILE = 'file';

    /** ファイルを選んで送ったことを、戻った画面へ伝えるセッションのキー（選び直すことを出す。名前は入れない） */
    public const FILE_CHOSEN = 'engineer_registration_file_chosen';

    /** ファイルを受け取れない間に、欄の代わりに出す文と、送られたときの誤りの文 */
    public const FILE_UNAVAILABLE = 'いまはファイルを受け取れません。ファイルを付けずに登録できます。';

    public const FILE_NOT_STORED = 'ファイルを保存できなかったので、登録していません。もう一度ファイルを選んで送るか、ファイルを付けずに登録してください。';

    /** 受け取れない種類のときの文。断るものは並べない */
    private const FILE_UNSUPPORTED = '受け取れるのは、PDF（.pdf）・Excel（.xlsx）・Word（.docx）だけです。パスワードは外してください。これらのファイルなのに受け取れないときは、開いて保存し直すか、PDF にしてください。';

    private const FILE_HAS_MACRO = 'このファイルにはマクロが入っているので、受け取れません。マクロの無い形（.xlsx か .docx）で保存し直すか、PDF にしてから、もう一度選んでください。';

    private const FILE_EMPTY = '中身が空のファイルは受け取れません。もう一度選んでください。';

    /** PHP が受け取れなかった理由のうち、サーバーの側のもの（一時の置き場所が無い・書けない・拡張機能が止めた） */
    private const SERVER_ERRORS = [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION];

    public const YEARS_MAX = 60;

    private ?EngineerLeadUpload $upload = null;

    /** 改行を書ける欄 */
    private const MULTILINE = ['skills', 'desired_work_style', 'profile_text'];

    public function authorize(EngineerRegistrationGuard $guard): bool
    {
        $guard->ensureOpen();

        return true;
    }

    /**
     * 改行を LF に揃える（SkillSheetRequest と同じ。CRLF のままだと、改行の分だけ上限に早く達する）
     */
    protected function prepareForValidation(): void
    {
        foreach (self::MULTILINE as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => str_replace(["\r\n", "\r"], "\n", $value)]);
            }
        }
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        // UTF-8 でない値は、DB が拒否して保存の失敗になる前に、入力の誤りにする
        $encoding = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail(':attributeに使えない文字があります。入力し直してください。');
            }
        };
        $singleLine = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/\p{Cc}/u', $value) === 1) {
                $fail(':attributeに、改行などの使えない文字があります。入力し直してください。');
            }
        };
        $text = ['bail', 'string', $encoding, 'max:'.ClientRequest::TEXT_MAX];
        $line = ['bail', 'string', $encoding, $singleLine, 'max:'.ClientRequest::STRING_MAX];

        return [
            'name' => ['required', ...$line],
            'email' => User::emailRules(),
            'residence' => ['nullable', ...$line],
            'years_of_experience' => ['bail', 'nullable', 'integer', 'min:0', 'max:'.self::YEARS_MAX],
            'skills' => ['required', ...$text],
            'desired_work_style' => ['nullable', ...$text],
            'profile_text' => ['nullable', ...$text],
            'consent' => ['accepted'],
            self::FILE => ['bail', 'nullable', 'file', 'max:'.app(EngineerLeadFileLimit::class)->kilobytes, $this->checkFile(...)],
        ];
    }

    /**
     * 見えない欄と、画面を開いた後に利用目的の文が変わったかを見る。ほかの誤りと一緒に出す
     *
     * @return list<Closure(Validator): void>
     */
    public function after(EngineerRegistrationGuard $guard, EngineerRegistrationSettings $settings): array
    {
        return [
            function (Validator $validator) use ($guard, $settings): void {
                if (! in_array($this->input(self::HIDDEN_FIELD), [null, ''], true)) {
                    $guard->warn(RegistrationRefusal::HiddenFieldFilled);
                    $validator->errors()->add(self::ERROR, '送信できませんでした。入力した内容は登録していません。もう一度送ってください。続けて送れないときは、問い合わせ先（'.$settings->contact().'）へ連絡してください。');
                }
            },
            function (Validator $validator) use ($settings): void {
                if ($this->input(self::PURPOSE_KEY) !== $settings->purposeKey()) {
                    $validator->errors()->add(self::PURPOSE_KEY, '画面を開いた後に、利用目的の文が変わりました。入力した内容は登録していません。新しい文を読み、同意の印を付け直してください。');
                }
            },
            // 2つ以上か、ほかの名前の欄に付けたファイル
            function (Validator $validator): void {
                if (count($this->sentFiles()) > ($this->file(self::FILE) instanceof UploadedFile ? 1 : 0) && ! $validator->errors()->has(self::FILE)) {
                    $validator->errors()->add(self::FILE, self::oneFile());
                }
            },
        ];
    }

    /**
     * 大きさの上限を通ったファイルの、中身と種類を確かめる
     *
     * @param  Closure(string): mixed  $fail
     */
    private function checkFile(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || (int) $value->getSize() === 0) {
            $fail(self::FILE_EMPTY);

            return;
        }

        try {
            $this->upload = EngineerLeadUpload::check($value);
        } catch (EngineerLeadFileMacroException) {
            $fail(self::FILE_HAS_MACRO);

            return;
        }

        if ($this->upload === null) {
            $fail(self::FILE_UNSUPPORTED);
        }
    }

    /**
     * 種類を確かめたファイル（検査を通った後に呼ぶ）。選ばずに送ったときは null
     */
    public function upload(): ?EngineerLeadUpload
    {
        if ($this->upload === null && $this->hasChosenFile()) {
            throw new LogicException('入力の検査を通る前に、ファイルを取り出した');
        }

        return $this->upload;
    }

    /**
     * 送られたファイルのすべて（欄の名前によらない。PHP が受け取れなかったものも含み、何も選ばれていない欄は含まない）
     *
     * @return list<UploadedFile>
     */
    private function sentFiles(): array
    {
        return array_values(array_filter(Arr::flatten($this->allFiles()), fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /**
     * ファイルを選んで送ったか（受け取れなかったものを含む）
     */
    public function hasChosenFile(): bool
    {
        return $this->sentFiles() !== [];
    }

    /**
     * PHP が受け取れなかった理由の番号（大きさによるものと、受け取れたときは null）
     */
    private function receiveError(): ?int
    {
        $file = $this->file(self::FILE);

        return $file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_PARTIAL, ...self::SERVER_ERRORS], true) ? $file->getError() : null;
    }

    /**
     * 数と、実際に送れる大きさの上限の文。ファイルを受け取れない設定なら、そのこと
     */
    private static function oneFile(): string
    {
        $limit = app(EngineerLeadFileLimit::class);

        return $limit->kilobytes === 0 ? self::FILE_UNAVAILABLE : '1つ '.$limit->label().' までのファイルを1つ選んでください。';
    }

    /**
     * 大きすぎるときの文。送る前にも、画面が同じ文を出す
     */
    public static function fileTooLarge(): string
    {
        $limit = self::oneFile();

        return $limit === self::FILE_UNAVAILABLE ? $limit : 'ファイルが大きすぎます。'.$limit;
    }

    /**
     * サーバーの側の理由で PHP が受け取れなかったときは、理由の番号（UPLOAD_ERR_*）だけをログに残す（送られた名前は氏名を含みうるので残さない）。
     * 戻った画面のために、ファイルを選んでいたことも残す
     */
    protected function failedValidation(ValidatorContract $validator): void
    {
        $error = $this->receiveError();

        if (in_array($error, self::SERVER_ERRORS, true)) {
            Log::error('登録フォームのファイルを PHP が受け取れなかった', ['upload_error' => $error]);
        }

        if ($this->hasChosenFile()) {
            $this->session()->flash(self::FILE_CHOSEN, true);
        }

        parent::failedValidation($validator);
    }

    /**
     * 保存する内容（検査を通った後に呼ぶ）。空の任意の欄は null
     *
     * @return array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}
     */
    public function content(): array
    {
        return [
            'name' => $this->string('name')->toString(),
            'email' => $this->string('email')->toString(),
            'residence' => $this->optional('residence'),
            'years_of_experience' => $this->filled('years_of_experience') ? $this->integer('years_of_experience') : null,
            'skills' => $this->string('skills')->toString(),
            'desired_work_style' => $this->optional('desired_work_style'),
            'profile_text' => $this->optional('profile_text'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'consent.accepted' => '利用目的を読み、同意の印を付けてください。',
            self::FILE.'.file' => self::oneFile(),
            self::FILE.'.max' => self::fileTooLarge(),
            self::FILE.'.uploaded' => $this->receiveError() === null ? self::fileTooLarge() : 'ファイルを受け取りきれなかったので、登録していません。もう一度ファイルを選んで送るか、ファイルを付けずに登録してください。',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => '氏名',
            'residence' => '居住地',
            'years_of_experience' => '経験年数',
            'skills' => 'スキル',
            'desired_work_style' => '希望する働き方',
            'profile_text' => '自由記述メモ',
        ];
    }

    /**
     * 誤りがあるときに戻す先。直前の URL や要求のホスト名に左右されない
     */
    protected function getRedirectUrl(): string
    {
        return app(EngineerRegistrationSettings::class)->url('engineer-registration.create');
    }

    private function optional(string $field): ?string
    {
        return $this->filled($field) ? $this->string($field)->toString() : null;
    }
}
