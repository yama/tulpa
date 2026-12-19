<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * 最初のオーナーを作る（ExecPlan 007 U4。access-control-and-roles.md「6.5」「6.6」）
 *
 * - オーナーが既にいれば、何も作らずに失敗する
 * - メールアドレスは User::emailRules() に加えて使用中でないこと、パスワードは Password::defaults()（AppServiceProvider。
 *   12文字以上・72バイト以下）と、確認の入力との一致を見る
 * - 同時に実行しても2人にならないよう、オーナーの有無の確認から作成までを DB の名前付きロック（GET_LOCK。MySQL と
 *   MariaDB の両方にあり、分離レベルやギャップロックに左右されない）で1つずつにする。ロックの名前は DB の名前ごとに
 *   分ける（共有ホスティングでは、同じ DB サーバに別の Tulpa が同居しうるため）
 * - 失敗は ValidationException で返す。入力の値（パスワード）は文に含めない
 */
final class CreateFirstOwner
{
    public const LOCK_TIMEOUT_SECONDS = 10;

    public function __construct(private readonly int $lockTimeoutSeconds = self::LOCK_TIMEOUT_SECONDS) {}

    /**
     * オーナーが既にいるか（コマンドが入力を聞く前に確かめる。作成の可否は handle() がロックの中でもう一度見る）
     */
    public function ownerExists(): bool
    {
        return User::query()->where('role', UserRole::Owner)->exists();
    }

    /**
     * @throws ValidationException 入力の誤り・オーナーが既にいる・別の作成が実行中
     */
    public function handle(string $name, string $email, string $password, string $passwordConfirmation): User
    {
        $validated = Validator::make(
            [
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'password_confirmation' => $passwordConfirmation,
            ],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => [...User::emailRules(), Rule::unique('users', 'email')],
                'password' => ['required', Password::defaults(), 'confirmed'],
            ],
        )->validate();

        $connection = DB::connection();
        $lock = self::lockName($connection);
        if (! self::acquire($connection, $lock, $this->lockTimeoutSeconds)) {
            throw ValidationException::withMessages([
                'owner' => '別の端末でオーナーを作っている途中です。終わってから、もう一度実行してください。',
            ]);
        }

        try {
            return $connection->transaction(function () use ($validated): User {
                if ($this->ownerExists()) {
                    throw ValidationException::withMessages([
                        'owner' => 'オーナーは既にいます。このコマンドは最初のオーナーを作るときだけ使えます。',
                    ]);
                }

                $user = new User([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => $validated['password'],
                ]);
                $user->role = UserRole::Owner;

                try {
                    $user->save();
                } catch (UniqueConstraintViolationException) {
                    // 検査の後に同じアドレスが作られたとき。例外の文には SQL の値（パスワードのハッシュ）が入るので出さない
                    throw ValidationException::withMessages([
                        'email' => __('validation.unique', ['attribute' => __('validation.attributes.email')]),
                    ]);
                }

                return $user;
            });
        } finally {
            $connection->select('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * オーナーの作成を1つずつにするロックの名前（接続先の DB ごと。GET_LOCK の名前は64文字まで）
     */
    public static function lockName(Connection $connection): string
    {
        self::ensureSupported($connection);

        return 'tulpa:create-owner:'.substr(hash('sha256', $connection->getDatabaseName()), 0, 32);
    }

    private static function acquire(Connection $connection, string $lock, int $timeoutSeconds): bool
    {
        $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lock, $timeoutSeconds]);

        // GET_LOCK は取れたら 1、時間切れなら 0、誤りなら NULL（ドライバによって整数か文字列で返る）
        return is_object($row) && isset($row->acquired) && in_array($row->acquired, [1, '1'], true);
    }

    private static function ensureSupported(Connection $connection): void
    {
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new LogicException("オーナーの作成は MySQL か MariaDB で行う（今の接続のドライバ: {$driver}）");
        }
    }
}
