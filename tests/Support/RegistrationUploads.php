<?php

namespace Tests\Support;

use App\Actions\EngineerLeadUpload;
use App\Actions\RegisterEngineerLead;
use App\Enums\EngineerLeadFileType;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * 登録の操作（RegisterEngineerLead）を、フォームを通さずに、添えられたファイルと一緒に呼ぶ道具（ExecPlan 031 U2）
 */
final class RegistrationUploads
{
    /**
     * 例の値（ExecPlan 028 の受け入れ条件）
     *
     * @return array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}
     */
    public static function content(string $name = '山田 花子'): array
    {
        return [
            'name' => $name, 'email' => 'hanako@example.com', 'residence' => '東京都', 'years_of_experience' => 8,
            'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日・リモート', 'profile_text' => '3月から参加できます',
        ];
    }

    public static function upload(string $name = '職務経歴書.pdf', ?string $content = null): EngineerLeadUpload
    {
        return new EngineerLeadUpload(WorkReportUploads::upload($name, $content ?? EngineerLeadFiles::content()), $name, EngineerLeadFileType::Pdf);
    }

    public static function register(string $ip = '192.0.2.1', ?EngineerLeadUpload $upload = null): void
    {
        app(RegisterEngineerLead::class)->handle(self::content(), $ip, $upload ?? self::upload());
    }

    /**
     * 同じ DB への、もう1本の接続。別の人の送信（別のプロセス）の代わりに使う
     */
    public static function otherConnection(): Connection
    {
        config(['database.connections.registration-file-other' => config('database.connections.'.config()->string('database.default'))]);

        return DB::connection('registration-file-other');
    }

    /**
     * 登録の順番待ちのロックを、どの接続も持っていないか
     */
    public static function isLockFree(): bool
    {
        return self::otherConnection()->scalar('select is_used_lock(?)', [RegisterEngineerLead::mutexName()]) === null;
    }
}
