<?php

namespace App\Services\Demo;

use App\Enums\ProjectStatus;

/**
 * サンプルのクライアント・クライアント担当者・案件（ExecPlan 040 U1）。会社名には「（見本）」を付け、住所は市区町村までにする
 * （実在の会社に当たらないように。open-questions.md「2.27」）
 */
final class SampleClients
{
    public const NAME_PREFIX = '（見本）';

    /** 会社名・住所・社内用メモ。1番は案内する担当者の会社で、案件が5件。最後の会社には案件が無い */
    private const CLIENTS = [
        ['あおぞら物流株式会社', '東京都江東区', '倉庫と配送の会社。発注の相談は、月初に来ることが多い。'],
        ['株式会社みなと食品', '神奈川県横浜市', '食品の卸。窓口は情報システム部。'],
        ['ひまわり信用サービス株式会社', '東京都千代田区', '作業する端末は、先方から借りる。'],
        ['株式会社こもれび不動産', '東京都世田谷区', null],
        ['かわせみ印刷株式会社', '埼玉県川口市', '週1日の出社がある。'],
        ['株式会社ほしぞら教育', '東京都文京区', '学期の始まりの前は、変更を止める。'],
        ['まつば電機株式会社', '大阪府大阪市', null],
        ['株式会社しらかば医療機器', '長野県松本市', 'フルリモート。会議は週に1回。'],
        ['つばめ観光株式会社', '京都府京都市', '繁忙期は春と秋。'],
        ['株式会社なぎさ水産', '福岡県福岡市', null],
        ['やまびこ建設株式会社', '愛知県名古屋市', '現場の人が使う画面が多い。'],
        ['株式会社こだま通信', '東京都港区', '深夜の作業は、事前の相談が要る。'],
        ['もみじ保険サービス株式会社', '広島県広島市', null],
        ['株式会社すずらん化粧品', '東京都渋谷区', '通販のサイトの改善が中心。'],
        ['ふたば農業機械株式会社', '北海道札幌市', null],
        ['株式会社あけぼの出版', '東京都新宿区', '電子書籍の事業を広げている。'],
        ['せせらぎ環境サービス株式会社', '静岡県静岡市', null],
        ['株式会社いろは文具', '兵庫県神戸市', '初回の打ち合わせが済んだところ。案件はこれから。'],
    ];

    /** 担当者の氏名と、会社の番号 */
    private const CONTACTS = [
        ['田村 浩一', 1], ['大野 真紀', 2], ['高木 康介', 3], ['丸山 聡子', 4], ['今井 雅人', 5], ['河野 友香', 6], ['藤原 哲也', 7], ['村田 久美', 8], ['武田 伸一', 9], ['上野 綾', 10],
        ['杉山 和彦', 11], ['千葉 涼子', 12], ['増田 徹', 13], ['小島 瑞穂', 14], ['菅原 勇', 15], ['平野 朋子', 16], ['久保 智也', 17], ['野口 由香', 18],
        ['松井 孝', 1], ['菊地 晴美', 2], ['佐野 一樹', 3], ['木下 奈緒', 4], ['新井 秀明', 5], ['渡部 裕子', 6], ['桜井 淳', 7], ['安藤 優', 8], ['五十嵐 茂', 9], ['水野 早苗', 10],
        ['北村 幸男', 11], ['福島 弥生', 12],
    ];

    /** まだユーザーの無い担当者の番号。25・26 は、招待中（SampleLeads） */
    private const CONTACTS_WITHOUT_USER = [18, 25, 26, 27, 28, 29, 30];

    /** 無効にした担当者の番号 */
    private const INACTIVE_CONTACT = 24;

    /** 会社の番号・案件名・説明・必要なスキル・単価の下限と上限（万円）・勤務地・稼働率・状態 */
    private const PROJECTS = [
        [1, '配送管理システムの刷新', '配送の計画と実績を1つの画面で見られるように、作り直す。', 'PHP、Laravel、MySQL', 50, 60, 'フルリモート', 60, ProjectStatus::Active],
        [1, '倉庫の在庫を見る API の開発', '倉庫ごとの在庫を、取引先のシステムへ渡す API を作る。', 'Go、PostgreSQL、AWS', 75, 90, '東京都江東区（週1日の出社）', 100, ProjectStatus::Active],
        [1, '配送員向けアプリの改善', '配達の完了を記録するアプリを、片手で使えるように直す。', 'Kotlin、Android', 70, 85, 'フルリモート', 80, ProjectStatus::Active],
        [1, '送り状データの取り込み', '取引先ごとに違う送り状のファイルを、自動で取り込む。', 'Python、Django', 65, 80, 'フルリモート', 100, ProjectStatus::Active],
        [1, '車両の点検記録の電子化', '紙で残していた点検の記録を、タブレットで入れられるようにした。', 'TypeScript、React', 65, 75, '東京都江東区', 100, ProjectStatus::Ended],
        [2, '受発注サイトの保守', '取引先が使う受発注のサイトの、不具合の対応と小さな改善。', 'PHP、MySQL', 45, 50, 'フルリモート', 40, ProjectStatus::Active],
        [2, '賞味期限の管理機能の追加', '倉庫の入荷から出荷までの賞味期限を追えるようにする。', 'Java、Spring Boot', 75, 90, '神奈川県横浜市（週2日の出社）', 100, ProjectStatus::Active],
        [2, '商品マスターの整理', '重なっていた商品の情報を1つにまとめ、更新の手順を決めた。', 'SQL、Python', 60, 70, 'フルリモート', 100, ProjectStatus::Ended],
        [3, '入出金の照合の自動化', '銀行の明細と社内の記録を突き合わせ、違うものだけを人に見せる。', 'Java、PostgreSQL', 85, 100, '東京都千代田区（週3日の出社）', 100, ProjectStatus::Active],
        [3, '会員サイトの作り直し', '古い会員サイトを、スマートフォンで使いやすい形に作り直す。', 'TypeScript、Next.js', 80, 95, 'フルリモート', 100, ProjectStatus::Active],
        [3, '監査用の記録の検索', '操作の記録を、日付と人で素早く探せるようにする。', 'Java、OpenSearch', 85, 100, '東京都千代田区', 100, ProjectStatus::BeforeStart],
        [4, '物件の検索サイトの改善', '地図からの検索を速くし、条件を保存できるようにする。', 'Ruby on Rails、React', 75, 88, 'フルリモート', 100, ProjectStatus::Active],
        [4, '内見の予約の仕組みづくり', '空いている時間を選ぶだけで、内見を予約できるようにする。', 'TypeScript、Node.js', 50, 60, 'フルリモート', 60, ProjectStatus::Active],
        [4, '契約書の控えの電子化', '紙の控えを電子化し、物件ごとに探せるようにした。', 'PHP、Laravel', 60, 72, '東京都世田谷区', 100, ProjectStatus::Ended],
        [5, '印刷の見積もりの自動計算', '紙の種類と部数から、その場で見積もりを出す。', 'PHP、Laravel、Vue.js', 70, 82, '埼玉県川口市（週1日の出社）', 100, ProjectStatus::Active],
        [5, '入稿データの検査ツール', '入稿されたファイルの不備を、受け取った時に知らせる。', 'Python', 70, 80, 'フルリモート', 80, ProjectStatus::Active],
        [6, '学習アプリの新しい教材画面', '動画と問題を行き来できる画面を作る。', 'Swift、SwiftUI', 80, 95, 'フルリモート', 100, ProjectStatus::Active],
        [6, '成績の集計の高速化', '学期末に遅くなる集計を、夜の間に済ませておく形に変える。', 'Ruby、MySQL', 75, 88, 'フルリモート', 100, ProjectStatus::Active],
        [7, '部品の発注の画面の改善', '入力の手間が多い発注の画面を、少ない操作で済むように直す。', 'C#、.NET', 50, 58, '大阪府大阪市（週1日の出社）', 60, ProjectStatus::Active],
        [7, '検査機器のデータの収集', '工場の検査機器のデータを集め、1か所で見られるようにした。', 'Python、AWS', 75, 90, '大阪府大阪市', 100, ProjectStatus::Ended],
        [8, '医療機器の保守の受付サイト', '修理の依頼から完了までを、病院の担当者が確かめられるようにする。', 'PHP、Laravel', 75, 88, 'フルリモート', 100, ProjectStatus::Active],
        [8, 'クラウドへの移行', '社内のサーバーで動く仕組みを、順にクラウドへ移す。', 'AWS、Terraform', 95, 115, 'フルリモート', 100, ProjectStatus::Active],
        [9, '宿の予約サイトの改善', '予約の途中でやめる人を減らすために、画面の流れを見直す。', 'TypeScript、Nuxt', 70, 85, 'フルリモート', 100, ProjectStatus::Active],
        [9, '多言語の案内ページ', '観光の案内を、英語と中国語でも出せるようにする。', 'PHP、Laravel', 65, 78, 'フルリモート', 80, ProjectStatus::BeforeStart],
        [10, '漁獲量の記録アプリ', '船の上でも使えるように、電波が無くても記録できる形にする。', 'Kotlin、Firebase', 75, 90, '福岡県福岡市（月1日の出社）', 100, ProjectStatus::Active],
        [10, '市場への出荷データの連携', '市場ごとに形の違うデータを、自動で作って送れるようにした。', 'Go', 70, 85, 'フルリモート', 100, ProjectStatus::Ended],
        [11, '工事の写真の整理', '現場で撮った写真を、工事と場所ごとに自動で分ける。', 'Python、AWS', 80, 95, 'フルリモート', 100, ProjectStatus::Active],
        [11, '協力会社とのやりとりの画面', '図面と連絡を、工事ごとに1か所で見られるようにする。', 'TypeScript、React', 75, 90, '愛知県名古屋市（週1日の出社）', 100, ProjectStatus::Active],
        [12, '回線の申し込みサイト', '申し込みの入力を短くし、途中から続けられるようにする。', 'Java、Spring Boot', 80, 98, '東京都港区（週2日の出社）', 100, ProjectStatus::Active],
        [12, '障害の知らせの自動化', '監視の仕組みからの知らせを、担当ごとに振り分けるようにした。', 'Go、Kubernetes', 90, 110, 'フルリモート', 100, ProjectStatus::Ended],
        [13, '保険の見積もりの画面', '条件を変えながら、見積もりを並べて比べられるようにする。', 'Vue.js、TypeScript', 75, 90, '広島県広島市', 100, ProjectStatus::Active],
        [13, '問い合わせの分類', '届いた問い合わせを内容で分け、担当へ回す。', 'Python、機械学習', 90, 110, 'フルリモート', 100, ProjectStatus::BeforeStart],
        [14, '通販サイトの速度の改善', '商品の一覧と検索を速くする。', 'PHP、MySQL、Redis', 80, 95, 'フルリモート', 100, ProjectStatus::Active],
        [14, '定期購入の仕組みの追加', '毎月の購入の休止と再開を、買う人が自分でできるようにした。', 'Ruby on Rails', 75, 88, 'フルリモート', 100, ProjectStatus::Ended],
        [15, '農業機械の稼働の見える化', '畑の機械の位置と動いた時間を、地図の上に出す。', 'Go、Google Cloud', 85, 105, 'フルリモート', 100, ProjectStatus::Active],
        [15, '部品カタログの検索', '型番が分からなくても、写真と場所から部品を探せるようにする。', 'TypeScript、React', 75, 88, 'フルリモート', 100, ProjectStatus::Active],
        [16, '電子書籍の配信の改善', '大きな本でも、すぐに読み始められるようにする。', 'TypeScript、AWS', 45, 52, 'フルリモート', 40, ProjectStatus::Active],
        [16, '原稿の進み具合の管理', '編集の人が使う表計算のファイルを、画面に置き換えた。', 'PHP、Laravel', 60, 72, '東京都新宿区', 100, ProjectStatus::Ended],
        [17, '水質の測定値のダッシュボード', '測定の値を集め、いつもと違う動きを知らせる。', 'Python、Grafana', 48, 55, 'フルリモート', 40, ProjectStatus::Active],
        [17, '回収の経路の計算', '車の数と時間から、回る順番の案を出す。', 'Python、Google Cloud', 95, 120, 'フルリモート', 100, ProjectStatus::BeforeStart],
    ];

    /** 案件の番号 => 商流。無い案件は空のまま。クライアントに近い順に並べる */
    private const COMMERCIAL_FLOWS = [
        1 => '自社（クライアントと直接）',
        2 => '（見本）つきかげシステム株式会社 → 自社',
        6 => '自社（クライアントと直接）',
        9 => '（見本）株式会社あさぎり情報 → （見本）みちしお開発株式会社 → 自社',
        12 => '（見本）つきかげシステム株式会社 → 自社',
        21 => '自社（クライアントと直接）',
        29 => '（見本）株式会社あさぎり情報 → 自社',
    ];

    /**
     * クライアント・担当者・案件を入れる
     *
     * @param  list<SampleContract>  $plan
     * @param  array<int|string, int>  $userIds  メールアドレス => users の id
     * @return array<int, int> 案件の番号 => projects の id
     */
    public static function insert(SampleWriter $writer, SampleCalendar $calendar, array $plan, array $userIds): array
    {
        $writer->insert('clients', array_map(fn (int $index, array $client): array => [
            'name' => self::NAME_PREFIX.$client[0], 'address' => $client[1], 'notes' => $client[2],
            'created_at' => $createdAt = self::clientCreatedAt($calendar, $index + 1), 'updated_at' => $createdAt,
        ], array_keys(self::CLIENTS), self::CLIENTS));
        $clientIds = $writer->ids('clients', 'name');
        $clientId = fn (int $number): int => $clientIds[self::NAME_PREFIX.self::CLIENTS[$number - 1][0]];

        $writer->insert('client_contacts', array_map(fn (int $index, array $contact): array => [
            'client_id' => $clientId($contact[1]),
            'user_id' => $userIds[DemoSample::email('client', $index + 1)] ?? null,
            'name' => $contact[0],
            'email' => DemoSample::email('client', $index + 1),
            'is_active' => (int) ($index + 1 !== self::INACTIVE_CONTACT),
            'created_at' => $createdAt = self::contactCreatedAt($calendar, $contact[1]),
            'updated_at' => $createdAt,
        ], array_keys(self::CONTACTS), self::CONTACTS));

        $writer->insert('projects', array_map(fn (int $index, array $project): array => [
            'client_id' => $clientId($project[0]),
            'title' => $project[1],
            'description' => $project[2],
            'skills' => $project[3],
            'rate_min' => $project[4] * 10000,
            'rate_max' => $project[5] * 10000,
            'location' => $project[6],
            'utilization_rate' => $project[7],
            'commercial_flow' => self::COMMERCIAL_FLOWS[$index + 1] ?? null,
            'status' => $project[8]->value,
            'created_at' => $createdAt = $calendar->recordedAt((SampleContracts::firstStart($plan, project: $index + 1) ?? $calendar->today)->subDays(20), 15, daysAgo: 6),
            'updated_at' => $createdAt,
        ], array_keys(self::PROJECTS), self::PROJECTS));
        $projectIds = $writer->ids('projects', 'title');

        $ids = [];
        foreach (self::PROJECTS as $index => $project) {
            $ids[$index + 1] = $projectIds[$project[1]];
        }

        return $ids;
    }

    /**
     * 登録の済んだ担当者（無効にした人を含む）の、氏名・メールアドレス・登録した日時。番号の順
     *
     * @return list<array{string, string, string}>
     */
    public static function registeredContacts(SampleCalendar $calendar): array
    {
        $registered = [];
        foreach (self::CONTACTS as $index => [$name, $client]) {
            if (! in_array($index + 1, self::CONTACTS_WITHOUT_USER, true)) {
                $registered[] = [$name, DemoSample::email('client', $index + 1), self::contactCreatedAt($calendar, $client)];
            }
        }

        return $registered;
    }

    /** 担当者の氏名 */
    public static function contactName(int $number): string
    {
        return self::CONTACTS[$number - 1][0];
    }

    /** 案件の会社の番号。案件のある会社では、同じ番号の担当者が登録済み */
    public static function clientOf(int $project): int
    {
        return self::PROJECTS[$project - 1][0];
    }

    /** 案件の稼働率（%） */
    public static function utilization(int $project): int
    {
        return self::PROJECTS[$project - 1][7];
    }

    /** 案件の単価の上限（円） */
    public static function maximumRate(int $project): int
    {
        return self::PROJECTS[$project - 1][5] * 10000;
    }

    private static function clientCreatedAt(SampleCalendar $calendar, int $client): string
    {
        return $calendar->recordedAt($calendar->firstDay(-14)->addDays($client), 13, daysAgo: 8);
    }

    private static function contactCreatedAt(SampleCalendar $calendar, int $client): string
    {
        return $calendar->recordedAt($calendar->firstDay(-14)->addDays($client), 14, daysAgo: 7);
    }
}
