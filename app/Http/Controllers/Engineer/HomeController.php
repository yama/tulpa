<?php

namespace App\Http\Controllers\Engineer;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * エンジニアのホーム（ExecPlan 013 U3。requirements.md「5.2.1」、work-record-and-report-design.md「3.1」「3.2」「3.5」）。
 *
 * 出すのは、本人の稼働中の契約と、今日の作業中の区間を持つ契約（Contract::shownOnEngineerHome）の、今日の区間と合計。
 * 単価などの契約の条件は取り出さない。前日以前の作業中の区間は出さない（催促になる。ExecPlan 013 の Decision Log）
 */
final class HomeController extends Controller
{
    public function __invoke(Request $request): View
    {
        $today = CarbonImmutable::today();
        // Engineer の無いエンジニアのロールのユーザーには、契約が無い（空状態を出す）
        $engineer = self::user($request)->engineer;

        $contracts = $engineer === null ? collect() : Contract::query()
            ->shownOnEngineerHome($engineer, $today)
            ->withWorkRecordsOn($today)
            ->get();

        return view('engineer.dashboard', ['contracts' => $contracts]);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }
}
