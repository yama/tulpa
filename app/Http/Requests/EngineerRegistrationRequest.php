<?php

namespace App\Http\Requests;

use App\Enums\RegistrationRefusal;
use App\Models\User;
use App\Services\EngineerRegistrationGuard;
use App\Services\EngineerRegistrationSettings;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * エンジニアの登録フォームの入力（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。
 *
 * - フォームが閉じていれば、入力を見る前に 404 にする
 * - 同じメールアドレスの登録があるかは調べず、伝えもしない
 * - content() が返す項目のほかは、送られても保存しない
 */
final class EngineerRegistrationRequest extends FormRequest
{
    /** 人には見えない欄の名前。自動の送信が埋めたら受け付けない。ブラウザやパスワード管理ツールが本物の人の分を埋めないよう、自動入力の対象になる語（url・name など）を使わない */
    public const HIDDEN_FIELD = 'entry_check';

    /** 画面に示した利用目的の文（EngineerRegistrationSettings::purposeKey()）を送る隠し欄の名前 */
    public const PURPOSE_KEY = 'purpose_key';

    /** 欄に結び付かない誤りのキー */
    public const ERROR = 'registration';

    public const YEARS_MAX = 60;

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
        ];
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
        return ['consent.accepted' => '利用目的を読み、同意の印を付けてください。'];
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
