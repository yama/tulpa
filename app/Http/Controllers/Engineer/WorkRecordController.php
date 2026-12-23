<?php

namespace App\Http\Controllers\Engineer;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * エンジニアの稼働記録の画面（ホーム・作業開始・作業終了・「稼働」・手動入力・作業終了を入れる画面・1件の記録の画面）のコントローラーが共通で使う、ログインしているエンジニアと、
 * ホームに出す契約の取り出し（ExecPlan 013 U4、015）
 */
abstract class WorkRecordController extends Controller
{
    /**
     * ログインしているエンジニア。Engineer の無いエンジニアのロールのユーザーなら null
     */
    protected static function engineer(Request $request): ?Engineer
    {
        $user = $request->user();

        return $user instanceof User ? $user->engineer : throw new AuthenticationException;
    }

    /**
     * ホームに出す契約（Contract::shownOnEngineerHome）と、その今日の区間。Engineer の無いユーザーには契約が無い。
     * 画面に出す列だけを読むので、Policy の判定には渡さない（engineer_id と contract_party_type を読んでいない）
     *
     * @return Collection<int, Contract>
     */
    protected static function contractsOnHome(Request $request, CarbonImmutable $today): Collection
    {
        $engineer = self::engineer($request);

        if ($engineer === null) {
            return new Collection;
        }

        return Contract::query()
            ->shownOnEngineerHome($engineer, $today)
            ->withWorkRecordsOn($today)
            ->get();
    }
}
