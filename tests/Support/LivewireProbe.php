<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;
use RuntimeException;

use function Pest\Laravel\actingAs;

/**
 * テスト用の Livewire コンポーネント（ExecPlan 007 U2）。ロールの制限のあるルートに置き、Livewire の更新の通信にも
 * ロールの制限がかかることを tests/Feature/EnsureUserHasRoleTest.php で確かめる。アプリには登録しない
 */
final class LivewireProbe extends Component
{
    public int $count = 0;

    public function increment(): void
    {
        $this->count++;
    }

    public function render(): string
    {
        return '<div>押した回数: {{ $count }}</div>';
    }

    /**
     * 名前のルートと同じミドルウェアのルートにこのコンポーネントを置き、$user で開いて、Livewire の更新の通信に送る
     * スナップショットを取り出す
     */
    public static function snapshotOnRouteLike(string $routeName, User $user): string
    {
        Livewire::component('livewire-probe', self::class);
        $route = Route::getRoutes()->getByName($routeName) ?? throw new RuntimeException("ルート {$routeName} が無い");
        $uri = '/'.trim($route->uri(), '/').'/livewire-probe';
        Route::get($uri, fn (): string => Blade::render('<livewire:livewire-probe />'))
            ->middleware(array_values(array_filter($route->gatherMiddleware(), is_string(...))));

        $html = (string) actingAs($user)->get($uri)->assertOk()->getContent();
        if (preg_match('/wire:snapshot="([^"]+)"/', $html, $matches) !== 1) {
            throw new RuntimeException('Livewire のスナップショットが無い');
        }

        return html_entity_decode($matches[1], ENT_QUOTES);
    }

    /**
     * increment() を呼ぶ更新の通信の本文
     *
     * @return array<string, mixed>
     */
    public static function incrementPayload(string $snapshot): array
    {
        return ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['method' => 'increment', 'params' => [], 'metadata' => []]],
        ]]];
    }
}
