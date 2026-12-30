<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * ファクトリが使うパスワード（ハッシュ済み。最初の1回だけ作る）
     */
    protected static ?string $password;

    /**
     * モデルの既定の状態。ロールは持たない（owner()・agent()・engineer()・clientContact() のどれかで付ける。
     * 付け忘れは保存の失敗になる）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * メールアドレスを未確認の状態にする
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * オーナーにする
     */
    public function owner(): static
    {
        return $this->role(UserRole::Owner);
    }

    /**
     * エージェントにする
     */
    public function agent(): static
    {
        return $this->role(UserRole::Agent);
    }

    /**
     * 無効にしたエージェントにする（ほかのロールは、DB の CHECK 制約が拒む）
     */
    public function deactivatedAgent(): static
    {
        return $this->agent()->state(['is_active' => false]);
    }

    /**
     * エンジニアにする。保存すると Engineer も1件できる
     */
    public function engineer(): static
    {
        return $this->engineerRoleOnly()->afterCreating(function (User $user): void {
            Engineer::factory()->for($user)->create();
        });
    }

    /**
     * ロールだけをエンジニアにし、Engineer は作らない（EngineerFactory と、Engineer を自分で付けるテストで使う）
     */
    public function engineerRoleOnly(): static
    {
        return $this->role(UserRole::Engineer);
    }

    /**
     * クライアント担当者にする
     */
    public function clientContact(): static
    {
        return $this->role(UserRole::ClientContact);
    }

    /**
     * ロールを付ける
     */
    private function role(UserRole $role): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => $role,
        ]);
    }
}
