<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * デモを始めるときに空かを見る表・リセットで消す表・触らない表の、ただ1つの一覧（access-control-and-roles.md「6.21」。ExecPlan 040 U1）。
 * 表を足したら、どれか1つに足す。足さないとテスト（DemoTablesTest）が落ちる。業務の表は EMPTIED に足す。サンプルの行を足すかは、その計画が決める。
 * 本物の DB に、ここに無い表があっても、読まず、消さない（同じ DB に、ほかのアプリの表がありうる）
 */
final class DemoTables
{
    /**
     * 空かを見て、消す表と、画面に出す名前。外部キーで指す側が先の、消す順。1行でもあれば始められず、リセットでは全部の行を消す
     *
     * @var array<string, string>
     */
    public const EMPTIED = [
        'work_report_events' => '稼働報告の履歴',
        'work_record_revisions' => '稼働記録の修正履歴',
        'work_reports' => '稼働報告',
        'work_report_files' => '現場指定のファイル',
        'work_records' => '稼働記録',
        'contracts' => '契約',
        'skill_sheets' => 'スキルシート',
        'engineers' => 'エンジニア',
        'invitations' => '招待',
        'interview_notes' => '面談メモ',
        'interview_supplements' => '面談の補足',
        'interview_supplement_links' => '面談の補足を書くリンク',
        'engineer_lead_files' => '見込みエンジニアの添付ファイル',
        'engineer_lead_mails' => '登録のメールと面談のリマインダーの記録',
        'engineer_leads' => '見込みエンジニア',
        'projects' => '案件',
        'client_contacts' => 'クライアント担当者',
        'clients' => 'クライアント',
        'push_subscriptions' => '通知を受け取る端末',
    ];

    /** 人で選んで、オーナーのほかの分だけを消す表。EMPTIED の後に、この順で消す。users は、最後 */
    public const SELECTED = ['password_reset_events', 'password_reset_tokens', 'sessions', 'users'];

    /** 触らない表（フレームワークのもの。個人の情報も、業務のデータも入れない） */
    public const KEPT = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    /** デモ中かの印。始めるときに作り、リセットの同じトランザクションで消す */
    public const MARKER = 'demo_runs';

    /** SELECTED のうち、件数を画面に出す表の名前。再設定リンクとセッションは、人が入れたデータではないので数えない */
    private const COUNTED = [
        'password_reset_events' => 'パスワードの再設定の記録',
        'users' => 'ユーザー（オーナーのほか）',
    ];

    /**
     * リセットで消える件数を、表ごとに数える（始めた直後の件数・画面・リセットで同じ形）。
     * ロックを付けると、確定した最新の行を数え、トランザクションが終わるまで、ほかの接続が行を足すのを待たせる
     *
     * @return array<string, int>
     */
    public static function counts(int $ownerId, bool $isLocked = false): array
    {
        $counts = [];
        foreach ([...array_keys(self::EMPTIED), ...array_keys(self::COUNTED)] as $table) {
            $counts[$table] = self::rows($table, $ownerId)->when($isLocked, fn (Builder $query) => $query->lockForUpdate())->count();
        }

        return $counts;
    }

    /**
     * 表の画面での名前
     *
     * @param  string  $table  counts() のキー
     */
    public static function label(string $table): string
    {
        return self::EMPTIED[$table] ?? self::COUNTED[$table];
    }

    /**
     * リセットで、この表から消える行。EMPTIED は全部の行で、SELECTED は、オーナーのほかの人の分
     */
    public static function rows(string $table, int $ownerId): Builder
    {
        $rows = DB::table($table);

        return match ($table) {
            'users' => $rows->where('id', '!=', $ownerId),
            'password_reset_events' => $rows->where('user_id', '!=', $ownerId),
            // 消える人の分だけ。未ログインのセッションと、誰のものでもない行は残す
            'password_reset_tokens' => $rows->whereIn('email', DB::table('users')->where('id', '!=', $ownerId)->select('email')),
            'sessions' => $rows->whereIn('user_id', DB::table('users')->where('id', '!=', $ownerId)->select('id')),
            default => self::allRows($table, $rows),
        };
    }

    /**
     * どの一覧にも無い表と、2つ以上に書いた表（無ければ空）。テストが、DB の全部の表を渡す
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public static function misplaced(array $tables): array
    {
        $listed = array_count_values([...array_keys(self::EMPTIED), ...self::SELECTED, ...self::KEPT, self::MARKER]);

        return array_values(array_filter($tables, fn (string $table): bool => ($listed[$table] ?? 0) !== 1));
    }

    /**
     * 一覧に無い表の、全部の行を渡さない
     */
    private static function allRows(string $table, Builder $rows): Builder
    {
        return isset(self::EMPTIED[$table]) ? $rows : throw new LogicException("消す表の一覧に無い: {$table}");
    }
}
