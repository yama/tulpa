<?php

namespace App\Services\Demo;

use App\Actions\InterviewSupplementLinkRules;
use App\Actions\InvitationRules;
use App\Enums\EngineerLeadFileType;
use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Enums\EngineerLeadStatus;
use App\Enums\FirstContactMethod;
use App\Enums\InterviewNoteAudience;
use App\Enums\InterviewReminderMode;
use App\Enums\InterviewSupplementSource;
use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Enums\InvitationType;
use App\Enums\PasswordResetEventType;
use App\Models\EngineerLeadFile;
use App\Services\EngineerRegistrationSettings;
use App\Services\InterviewReminderRules;
use Carbon\CarbonImmutable;

/**
 * サンプルの見込みエンジニアと、面談メモ・補足・補足のリンク・添付ファイル・メールの記録・招待・パスワードの再設定の記録（ExecPlan 040 U4）。
 * 規則は access-control-and-roles.md「6.7」〜「6.20」。
 *
 * - 見込みは、登録 → 初回連絡 → 面談 → 判断 → 招待 → 正式登録の順に進む。正式登録済みの人は、エンジニアと同じ氏名とメールアドレスを持つ
 * - 招待と補足のリンクの元の値は、作ったその場で捨て、ハッシュだけを入れる。画面にもログにも出さないので、誰も開けない
 * - メールの記録は、送った形にするだけで、1通も送らない
 * - 日時は、今日の面談の予定のほかは、どれも始めた日より前にする
 *
 * @phpstan-type Lead array{name: string, email: string, group: string, agent: int|null, created: CarbonImmutable, interview: CarbonImmutable|null, status: EngineerLeadStatus|null, next: CarbonImmutable|null, mode: InterviewReminderMode, engineer: int|null}
 */
final readonly class SampleLeads
{
    private const AWAITING = 'awaiting';

    private const TODAY = 'today';

    private const INVITED = 'invited';

    private const FOLLOW_UP = 'follow_up';

    private const READY = 'ready';

    private const ON_HOLD = 'on_hold';

    private const NOT_PURSUED = 'not_pursued';

    private const REGISTERED = 'registered';

    /** 正式登録の前の人。氏名・進み具合・登録した日（始めた日の何日前か）・担当のエージェント（番号。1番が案内する人で、5人を受け持つ） */
    private const OPEN = [
        ['吉田 蓮', self::AWAITING, 1, null], ['市川 美月', self::AWAITING, 1, 1], ['黒田 健', self::AWAITING, 2, 2], ['早川 真央', self::AWAITING, 2, 1],
        ['望月 亮太', self::AWAITING, 3, 3], ['浅野 里穂', self::AWAITING, 4, 2], ['関口 悟', self::AWAITING, 5, null], ['白石 菜摘', self::AWAITING, 6, 3],
        ['秋山 涼', self::TODAY, 9, 1], ['永井 文乃', self::TODAY, 8, 2],
        ['内田 大樹', self::INVITED, 24, 1], ['飯田 亜美', self::INVITED, 27, 2], ['大塚 隼人', self::INVITED, 35, 3],
        ['片山 紗季', self::FOLLOW_UP, 13, 1], ['本田 俊', self::FOLLOW_UP, 15, 2], ['川口 玲奈', self::FOLLOW_UP, 32, 3], ['宮本 和也', self::FOLLOW_UP, 48, 2], ['荒木 智子', self::FOLLOW_UP, 63, 3],
        ['須藤 光', self::READY, 18, 2], ['熊谷 遥', self::READY, 22, 3], ['大西 直人', self::READY, 29, 2], ['土屋 明日香', self::READY, 41, 3],
        ['松尾 慶', self::ON_HOLD, 52, 2], ['樋口 奈央', self::ON_HOLD, 70, 3],
        ['菅野 雄大', self::NOT_PURSUED, 57, 2], ['小池 梓', self::NOT_PURSUED, 84, 3],
    ];

    /** 正式登録済みの人の、エンジニアの番号（登録フォームから入った人。ほかのエンジニアは、見込みを持たない） */
    private const REGISTERED_ENGINEERS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 37, 38, 39, 40];

    /** 正式登録済みの人の、登録フォームから正式登録までの日数 */
    private const DAYS_TO_REGISTER = 21;

    /** 今日の面談の時刻（時・分）。並びは OPEN の順 */
    private const TODAY_TIMES = [[14, 0], [16, 30]];

    /** 当日の朝に、自動で面談を知らせた人 => 知らせる相手 */
    private const REMINDED = ['片山 紗季' => InterviewReminderMode::Agent, '本田 俊' => InterviewReminderMode::Lead];

    /** 受付完了のメールと、新規登録の通知を送れなかった人 */
    private const ACKNOWLEDGEMENT_FAILED = '黒田 健';

    private const NOTICE_FAILED = '川口 玲奈';

    /** ファイルを添えた人と、表示する名前 */
    private const FILES = [
        '市川 美月' => 'スキルシート_市川.pdf', '望月 亮太' => '職務経歴書.pdf', '秋山 涼' => '職務経歴書_秋山.pdf', '熊谷 遥' => 'スキルシート.pdf', '佐々木 翔太' => 'スキルシート_佐々木.pdf', '中村 彩' => '職務経歴書_中村.pdf',
    ];

    /** 面談の済んだ、正式登録の前の人の面談メモ。スキルは人ごとに順に割り当てるので、特定の技術の名前を書かない。進み具合ごとに、順に使う */
    private const NOTES = [
        self::INVITED => ['受け答えがていねいで、設計の理由も自分の言葉で説明できた。登録へ進める。', '画面と API の両方を任せられそう。来月から動けるとのこと。登録へ進める。', '小さなチームでの開発の経験が長い。希望の条件も合うので、登録へ進める。'],
        self::FOLLOW_UP => ['今の契約が続いているので、次の区切りの前にもう一度話す。', '希望は週3日。合う案件が出たら知らせる。', '運用の経験をもう少し聞きたい。次は技術の話を中心にする。', '独立したばかりで、進め方の質問が多かった。契約の流れを説明した。', 'フルリモートだけを希望。今ある案件では合うものが無いので、月に1回ほど連絡する。'],
        self::READY => ['業務システムの経験が長い。物流の案件に合いそう。', '要件の整理から入れる人。金融の案件を紹介する。', '1人でサービスを作って公開した経験がある。すぐに始められる。', 'テストを書く習慣がある。既にあるシステムの改善の案件が合う。'],
        self::ON_HOLD => ['今は別の仕事が決まっている。3か月後にもう一度連絡する。', '希望の単価と、今ある案件の単価に開きがある。条件の合う案件が出るまで待つ。'],
        self::NOT_PURSUED => ['希望は正社員での就職だった。業務委託の案件とは合わないので、見送る。', '希望の働き方が、扱っている案件と違っていた。本人とも話して、見送りにした。'],
    ];

    /** 正式登録済みの人の面談メモ。最後の1件は、本文を消してある */
    private const REGISTERED_NOTES = [
        'バックエンドが中心。小さく作って早く見せる進め方が得意とのこと。', '画面の使いやすさへの関心が高い。利用者の声を聞く案件が合う。', '大きなシステムの保守の経験が長い。引き継ぎの資料も自分で作れる。', 'データの取り込みと集計が得意。', '新しい技術を試しながら進めたいとのこと。',
        'チームのまとめ役の経験がある。', '週の半分は在宅を希望。', '途中から入った案件でも、自分で調べて進められる。', null,
    ];

    /** ログインした本人の補足（エンジニアの番号 => 文） */
    private const SUPPLEMENTS = [
        1 => '面談で話した配送のシステムでは、画面の設計も担当していました。', 3 => '平日の午前中は、連絡に早く返せます。', 5 => 'Docker を使った開発の環境づくりも経験があります。', 8 => '前の案件では、Android の版を上げる作業も担当しました。',
        11 => 'C# のほかに、TypeScript も1年ほど使っています。', 14 => '来月からは、週4日で働けます。', 37 => 'これまでに作ったものの一覧を、面談の後に整理しました。', 40 => '希望の勤務地に、横浜も加えてください。',
    ];

    /** 補足のリンクを渡した人 => リンクを出した日（始めた日の何日前か）と、届いた文（null は、本文を消してある） */
    private const LINKS = [
        '秋山 涼' => [3, ['面談の前に、最近の案件の内容を書きます。会員サイトの検索を、3人で作り直しました。', 'そのうち、画面の設計と実装を担当しました。']],
        '川口 玲奈' => [20, ['面談で話しそびれましたが、作ったシステムの運用も3年ほど担当していました。', null]],
    ];

    /** 見込みからでない招待。種類・氏名・担当者の番号・発行した日（始めた日の何日前か）・メールの結果 */
    private const OTHER_INVITATIONS = [
        [InvitationType::Engineer, '堀内 涼介', null, 2, InvitationMailResult::Sent], [InvitationType::Engineer, '岩崎 千夏', null, 4, InvitationMailResult::Failed],
        [InvitationType::ClientContact, null, 25, 3, InvitationMailResult::Sent], [InvitationType::ClientContact, null, 26, 1, InvitationMailResult::Sent],
        [InvitationType::Agent, '三宅 悠', null, 2, InvitationMailResult::Sent],
    ];

    /** 見込みからの招待を発行した日（始めた日の何日前か）と、メールの結果。3人目は期限切れで、メールの記録の無い、前からある招待 */
    private const LEAD_INVITATIONS = [[1, InvitationMailResult::Sent], [3, InvitationMailResult::Sent], [InvitationRules::VALID_DAYS + 3, null]];

    private const RESIDENCES = ['東京都杉並区', '神奈川県川崎市', '大阪府吹田市', null, '福岡県福岡市', '北海道札幌市', '愛知県名古屋市', '埼玉県さいたま市', '京都府京都市', '宮城県仙台市'];

    private const SKILLS = [
        'PHP、Laravel、MySQL', 'TypeScript、React、Next.js', 'Java、Spring Boot、Oracle Database', 'Python、FastAPI、PostgreSQL', 'Go、AWS、Terraform', 'Ruby on Rails、MySQL、Redis', 'Swift、SwiftUI', 'Kotlin、Android', 'C#、.NET、Azure', 'Vue.js、Nuxt、Figma', 'AWS、Docker、GitHub Actions',
    ];

    private const WORK_STYLES = ['フルリモート、週5日', '週3日から。平日の日中', '東京都内なら出社もできます', null, 'リモートが中心。月に数回の出社はできます', '週4日、10時から19時', '来月から。長く続く案件を希望します'];

    private const PROFILES = [
        '業務システムの開発を続けてきました。要件の整理から運用まで、ひととおり経験があります。', '自社のサービスを作る会社で、画面と API の両方を作っていました。独立して2年目です。', null,
        '受託の開発の会社で、小さなチームのまとめ役をしていました。設計の相談から入れます。', '個人でもアプリを作って公開しています。使う人の声を聞きながら直すのが好きです。', '既にあるシステムの速度の改善と、テストを足す作業が得意です。',
        'インフラの構築と監視の整備を中心に働いてきました。開発の経験も3年あります。', '大きなシステムの入れ替えに、2回参加しました。移す計画を立てるところから担当しました。',
    ];

    private const CANDIDATES = ['平日の午後（14時より後）', '来週の火曜日か木曜日', '平日の夕方（17時より前）', '午前中ならいつでも'];

    private const CONTACT_METHODS = [FirstContactMethod::Email, FirstContactMethod::Phone, FirstContactMethod::Email, FirstContactMethod::Message];

    /** 登録のときに示した文。導入者の会社の名前は入れない */
    private const CONSENT = '入力された情報と添付されたファイルは、（見本）の会社が、'.EngineerRegistrationSettings::USES.'のために使います。';

    /** @var list<Lead> */
    private array $leads;

    /**
     * @param  list<SampleContract>  $plan
     * @param  array<int|string, int>  $userIds  メールアドレス => users の id
     */
    public function __construct(private SampleWriter $writer, private SampleCalendar $calendar, private SampleFiles $files, array $plan, private array $userIds)
    {
        $leads = [...$this->registered($plan), ...$this->open()];
        // 番号の順が、登録した順になるようにする
        usort($leads, fn (array $a, array $b): int => $a['created'] <=> $b['created']);
        $this->leads = $leads;
    }

    /**
     * 見込みと、見込みだけを指す記録を入れる。エンジニアより先に入れる
     *
     * @return array<int, int> エンジニアの番号 => engineer_leads の id（正式登録済みの人の分）
     */
    public function insert(): array
    {
        $this->writer->insert('engineer_leads', array_map($this->leadRow(...), array_keys($this->leads), $this->leads));
        $ids = $this->writer->ids('engineer_leads', 'email');

        $this->insertMails($ids);
        $this->insertFiles($ids);
        $this->insertNotes($ids);
        $this->insertSupplements($ids);

        $byEngineer = [];
        foreach ($this->leads as $lead) {
            if ($lead['engineer'] !== null) {
                $byEngineer[$lead['engineer']] = $ids[$lead['email']];
            }
        }

        return $byEngineer;
    }

    /**
     * 招待を入れる。担当者の行を指すので、クライアントの後に入れる
     */
    public function insertInvitations(): void
    {
        $leadIds = $this->writer->ids('engineer_leads', 'email');
        $contactIds = $this->writer->ids('client_contacts', 'email');
        $rows = [];
        $invited = array_values(array_filter($this->open(), fn (array $lead): bool => $lead['group'] === self::INVITED));
        foreach ($invited as $index => $lead) {
            $rows[] = $this->invitationRow(InvitationType::Engineer, $lead['name'], $lead['email'], self::LEAD_INVITATIONS[$index][0], self::LEAD_INVITATIONS[$index][1], leadId: $leadIds[$lead['email']]);
        }
        foreach (self::OTHER_INVITATIONS as $index => [$type, $name, $contact, $daysAgo, $result]) {
            $email = $contact === null ? DemoSample::email('invited', $index + 1) : DemoSample::email('client', $contact);
            $rows[] = $this->invitationRow($type, $name ?? SampleClients::contactName((int) $contact), $email, $daysAgo, $result, contactId: $contact === null ? null : $contactIds[$email]);
        }
        $this->writer->insert('invitations', $rows);
    }

    /**
     * パスワードの再設定の記録。1人は、メールで頼んで決め直し、もう1人は、サーバーの端末から出してもらったリンクで決め直している。
     * リンクは残っていない。オーナーは登録したばかりなので、出した人にしない
     */
    public function insertPasswordResets(): void
    {
        $byMail = $this->at($this->calendar->today->subDays(3), 10, 5);
        $byTerminal = $this->at($this->calendar->today->subDays(2), 15, 20);
        $rows = [];
        foreach ([
            ['engineer', 12, PasswordResetEventType::LinkRequested, $byMail], ['engineer', 12, PasswordResetEventType::LinkMailSent, $byMail->addSeconds(2)],
            ['engineer', 12, PasswordResetEventType::Completed, $byMail->addMinutes(6)], ['engineer', 12, PasswordResetEventType::NoticeMailSent, $byMail->addMinutes(6)->addSeconds(2)],
            ['client', 4, PasswordResetEventType::LinkIssued, $byTerminal], ['client', 4, PasswordResetEventType::Completed, $byTerminal->addMinutes(12)],
        ] as [$kind, $number, $type, $at]) {
            $rows[] = ['user_id' => $this->userIds[DemoSample::email($kind, $number)], 'type' => $type->value, 'occurred_at' => $at->toDateTimeString()];
        }
        $this->writer->insert('password_reset_events', $rows);
    }

    /**
     * @return list<Lead>
     */
    private function open(): array
    {
        $leads = [];
        $today = 0;
        foreach (self::OPEN as $index => [$name, $group, $daysAgo, $agent]) {
            $created = $this->at($this->calendar->today->subDays($daysAgo), 9 + $index * 5 % 11, $index * 17 % 60);
            $leads[] = [
                'name' => $name,
                'email' => DemoSample::email('lead', $index + 1),
                'group' => $group,
                'agent' => $agent,
                'created' => $created,
                'interview' => match ($group) {
                    self::AWAITING => null,
                    self::TODAY => $this->at($this->calendar->today, ...self::TODAY_TIMES[$today++]),
                    default => self::interviewAfter($created, $index),
                },
                'status' => match ($group) {
                    self::FOLLOW_UP => EngineerLeadStatus::FollowUp,
                    self::READY, self::INVITED => EngineerLeadStatus::ReadyToIntroduce,
                    self::ON_HOLD => EngineerLeadStatus::OnHold,
                    self::NOT_PURSUED => EngineerLeadStatus::NotPursued,
                    default => null,
                },
                // 継続フォローのうち1人（$index が5の倍数の人）は、期日を過ぎている。ほかの人は、これからの日
                'next' => match ($group) {
                    self::FOLLOW_UP => $this->calendar->today->addDays([-2, 2, 5, 9, 14][$index % 5]),
                    self::READY => $this->calendar->today->addDays(1 + $index % 4),
                    self::ON_HOLD => $this->calendar->today->addDays(30 + $index),
                    default => null,
                },
                'mode' => self::REMINDED[$name] ?? InterviewReminderMode::Agent,
                'engineer' => null,
            ];
        }

        return $leads;
    }

    /**
     * @param  list<SampleContract>  $plan
     * @return list<Lead>
     */
    private function registered(array $plan): array
    {
        $leads = [];
        foreach (self::REGISTERED_ENGINEERS as $index => $number) {
            $created = CarbonImmutable::parse(SamplePeople::engineerCreatedAt($this->calendar, $plan, $number))->subDays(self::DAYS_TO_REGISTER)->setTime(9 + $index * 3 % 11, $index * 23 % 60);
            $leads[] = [
                'name' => SamplePeople::engineerName($number),
                'email' => DemoSample::email('engineer', $number),
                'group' => self::REGISTERED,
                // 4番は、今は無効のエージェント
                'agent' => 2 + $index % 3,
                'created' => $created,
                'interview' => self::interviewAfter($created, $index),
                'status' => EngineerLeadStatus::ReadyToIntroduce,
                'next' => null,
                'mode' => InterviewReminderMode::Agent,
                'engineer' => $number,
            ];
        }

        return $leads;
    }

    /**
     * 登録の1週間後の面談。土日に当たれば、前の金曜日にする
     */
    private static function interviewAfter(CarbonImmutable $created, int $index): CarbonImmutable
    {
        $day = $created->addDays(7);

        return ($day->isWeekend() ? $day->previousWeekday() : $day)->setTime([10, 14, 16][$index % 3], 0);
    }

    /**
     * @param  Lead  $lead
     * @return array<string, int|string|null>
     */
    private function leadRow(int $index, array $lead): array
    {
        $contacted = $lead['group'] === self::AWAITING ? null : $lead['created']->addDay()->setTime(11, $index * 7 % 60);
        $method = self::CONTACT_METHODS[$index % count(self::CONTACT_METHODS)];

        return [
            'name' => $lead['name'],
            'email' => $lead['email'],
            'residence' => self::RESIDENCES[$index % count(self::RESIDENCES)],
            'years_of_experience' => $index % 9 === 8 ? null : 2 + $index * 7 % 19,
            // 正式登録済みの人は、スキルシートと同じにする
            'skills' => $lead['engineer'] === null ? self::SKILLS[$index % count(self::SKILLS)] : SamplePeople::stack($lead['engineer']),
            'desired_work_style' => self::WORK_STYLES[$index % count(self::WORK_STYLES)],
            'profile_text' => self::PROFILES[$index % count(self::PROFILES)],
            'consented_at' => $lead['created']->toDateTimeString(),
            'consent_text' => self::CONSENT,
            'assigned_agent_id' => $lead['agent'] === null ? null : $this->agentId($lead['agent']),
            'first_contacted_at' => $contacted?->toDateTimeString(),
            'first_contact_method' => $contacted === null ? null : $method->value,
            'status' => $lead['status']?->value,
            'interview_candidates' => $lead['interview'] === null ? null : self::CANDIDATES[$index % count(self::CANDIDATES)],
            'interview_scheduled_at' => $lead['interview']?->toDateTimeString(),
            'next_action_on' => $lead['next']?->toDateString(),
            'reminder_mode' => $lead['mode']->value,
            'created_at' => $lead['created']->toDateTimeString(),
            // 面談の済んだ人は、面談の後に状態を決めている
            'updated_at' => ($lead['status'] === null ? $contacted ?? $lead['created'] : $lead['interview']?->addHours(2) ?? $lead['created'])->toDateTimeString(),
        ];
    }

    /**
     * 登録のメール（通知と受付完了）と、面談のリマインダーの記録
     *
     * @param  array<int|string, int>  $ids  メールアドレス => engineer_leads の id
     */
    private function insertMails(array $ids): void
    {
        $mails = [];
        foreach ($this->leads as $lead) {
            $id = $ids[$lead['email']];
            foreach ([[EngineerLeadMailType::RegistrationNotice, self::NOTICE_FAILED], [EngineerLeadMailType::RegistrationAcknowledgement, self::ACKNOWLEDGEMENT_FAILED]] as [$type, $failed]) {
                $mails[] = [$lead['created'], $id, $type, $lead['name'] !== $failed, null, null];
            }
            if ($lead['interview'] !== null && isset(self::REMINDED[$lead['name']])) {
                $mails[] = [$lead['interview']->setTime(InterviewReminderRules::AUTOMATIC_FROM_HOUR, 0, 4), $id, $lead['mode']->mailType(), true, null, $lead['interview']];
            }
            if ($lead['group'] === self::TODAY) {
                $mails[] = [$this->at($this->calendar->today->subDay(), 17, 10), $id, $lead['mode']->mailType(), true, $lead['agent'], $lead['interview']];
            }
        }
        // 番号の順が、記録した順になるようにする。いちばん新しい通知は、番号で決まる
        usort($mails, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $this->writer->insert('engineer_lead_mails', array_map(fn (array $mail): array => [
            'engineer_lead_id' => $mail[1],
            'type' => $mail[2]->value,
            'result' => ($mail[3] ? EngineerLeadMailResult::Sent : EngineerLeadMailResult::Failed)->value,
            'reason' => $mail[3] ? null : EngineerLeadMailReason::Refused->value,
            'recorded_at' => $mail[0]->toDateTimeString(),
            'sent_by_user_id' => $mail[4] === null ? null : $this->agentId($mail[4]),
            'interview_scheduled_at' => $mail[5]?->toDateTimeString(),
        ], $mails));
    }

    /**
     * @param  array<int|string, int>  $ids
     */
    private function insertFiles(array $ids): void
    {
        $rows = [];
        foreach ($this->leads as $index => $lead) {
            if (($name = self::FILES[$lead['name']] ?? null) !== null) {
                $content = SamplePdf::make('Skill sheet '.($index + 1).' - sample data');
                $type = EngineerLeadFileType::Pdf->value;
                $rows[] = [
                    'engineer_lead_id' => $ids[$lead['email']],
                    'name' => $name,
                    'path' => $this->files->place(EngineerLeadFile::DISK, EngineerLeadFile::DIRECTORY, $type, $content),
                    'type' => $type,
                    'size' => strlen($content),
                ];
            }
        }
        $this->writer->insert('engineer_lead_files', $rows);
    }

    /**
     * 面談の1時間後に、担当のエージェントが書いたメモ
     *
     * @param  array<int|string, int>  $ids
     */
    private function insertNotes(array $ids): void
    {
        $rows = [];
        $texts = [...self::NOTES, self::REGISTERED => self::REGISTERED_NOTES];
        foreach ($this->leads as $lead) {
            if ($lead['interview'] === null || $lead['agent'] === null || ($texts[$lead['group']] ?? []) === []) {
                continue;
            }
            $content = array_shift($texts[$lead['group']]);
            $at = $lead['interview']->addHour();
            $rows[] = [
                'engineer_lead_id' => $ids[$lead['email']],
                'author_user_id' => $this->agentId($lead['agent']),
                'audience' => InterviewNoteAudience::Internal->value,
                'content' => $content,
                'logged_at' => $at->toDateTimeString(),
                'erased_by_user_id' => $content === null ? $this->agentId($lead['agent']) : null,
                'erased_at' => $content === null ? $at->addMinutes(25)->toDateTimeString() : null,
            ];
        }
        usort($rows, fn (array $a, array $b): int => $a['logged_at'] <=> $b['logged_at']);
        $this->writer->insert('interview_notes', $rows);
    }

    /**
     * 正式登録の後に本人が書いた補足と、正式登録の前に渡したリンクと、そこから届いた補足
     *
     * @param  array<int|string, int>  $ids
     */
    private function insertSupplements(array $ids): void
    {
        $rows = $links = [];
        foreach ($this->leads as $index => $lead) {
            $text = $lead['engineer'] === null ? null : self::SUPPLEMENTS[$lead['engineer']] ?? null;
            if ($text !== null) {
                $at = $lead['created']->addDays(self::DAYS_TO_REGISTER + 2)->setTime(19, $index * 11 % 60);
                $rows[] = self::supplementRow($ids[$lead['email']], InterviewSupplementSource::Engineer, $text, $at, null);
            }
            if (($link = self::LINKS[$lead['name']] ?? null) !== null) {
                $issued = $this->at($this->calendar->today->subDays($link[0]), 15, 30);
                foreach ($link[1] as $order => $linked) {
                    $at = $issued->addDay()->setTime(20, $order * 15);
                    $rows[] = self::supplementRow($ids[$lead['email']], InterviewSupplementSource::Link, $linked, $at, $linked === null ? $this->agentId($lead['agent'] ?? 1) : null);
                }
                $links[] = [
                    'engineer_lead_id' => $ids[$lead['email']],
                    // 元の値は、ここで捨てる
                    'token_hash' => InterviewSupplementLinkRules::hash(InterviewSupplementLinkRules::newToken()),
                    'expires_at' => $issued->addDays(InterviewSupplementLinkRules::VALID_DAYS)->toDateTimeString(),
                    'received_count' => count($link[1]),
                    'created_at' => $issued->toDateTimeString(),
                    'updated_at' => $issued->addDay()->setTime(20, (count($link[1]) - 1) * 15)->toDateTimeString(),
                ];
            }
        }
        usort($rows, fn (array $a, array $b): int => $a['logged_at'] <=> $b['logged_at']);
        $this->writer->insert('interview_supplements', $rows);
        $this->writer->insert('interview_supplement_links', $links);
    }

    /**
     * @param  string|null  $content  null は、次の日の朝に本文を消したもの
     * @return array<string, int|string|null>
     */
    private static function supplementRow(int $leadId, InterviewSupplementSource $source, ?string $content, CarbonImmutable $at, ?int $erasedBy): array
    {
        return [
            'engineer_lead_id' => $leadId,
            'source' => $source->value,
            'content' => $content,
            'logged_at' => $at->toDateTimeString(),
            'erased_at' => $content === null ? $at->addDay()->setTime(9, 30)->toDateTimeString() : null,
            'erased_by_user_id' => $erasedBy,
        ];
    }

    /**
     * @param  InvitationMailResult|null  $result  メールの結果（null は、記録を残す前からある招待）
     * @return array<string, int|string|null>
     */
    private function invitationRow(InvitationType $type, string $name, string $email, int $daysAgo, ?InvitationMailResult $result, ?int $leadId = null, ?int $contactId = null): array
    {
        $issued = $this->at($this->calendar->today->subDays($daysAgo), 16, 40);

        return [
            'uuid' => InvitationRules::newUuid(),
            'type' => $type->value,
            'name' => $name,
            'email' => $email,
            'engineer_lead_id' => $leadId,
            'client_contact_id' => $contactId,
            // 元の値は、ここで捨てる。画面から再発行すれば、新しいリンクが出る
            'token_hash' => InvitationRules::hash(InvitationRules::newToken()),
            'expires_at' => $issued->addDays(InvitationRules::VALID_DAYS)->toDateTimeString(),
            'version' => 1,
            'created_at' => $issued->toDateTimeString(),
            'updated_at' => $issued->addSeconds($result === null ? 0 : 2)->toDateTimeString(),
            'mail_result' => $result?->value,
            'mail_reason' => $result === InvitationMailResult::Failed ? InvitationMailReason::Refused->value : null,
            'mail_recorded_at' => $result === null ? null : $issued->addSeconds(2)->toDateTimeString(),
        ];
    }

    private function agentId(int $number): int
    {
        return $this->userIds[DemoSample::email('agent', $number)];
    }

    private function at(CarbonImmutable $day, int $hour, int $minute): CarbonImmutable
    {
        return $day->setTime($hour, $minute);
    }
}
