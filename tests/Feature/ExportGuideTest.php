<?php

use App\Services\Export\ExportCatalog;
use App\Services\Export\ExportColumn;
use Tests\Support\RepositoryFiles;

// 導入ガイドの「データの書き出し」が、実物と合い、要ることを落としていないこと（ExecPlan 042）

function exportGuide(string $heading): string
{
    $guide = explode("\n## ", explode("\n## データの書き出し\n", RepositoryFiles::contents('docs/setup/installation.md'))[1] ?? '')[0];

    return explode("\n### ", explode("\n### {$heading}\n", $guide)[1] ?? '')[0];
}

test('[U1] 取り出す人に要ることが、すべて書いてある', function (string $heading, array $texts) {
    /** @var list<string> $texts */
    foreach ($texts as $text) {
        expect(exportGuide($heading))->toContain($text);
    }
})->with([
    '取り出し方' => ['取り出し方', ['「データの書き出し」を開く', '画面の件数と合う', '取り出した後は Tulpa の外にある', '要らなくなったら消す']],
    '入らないもの' => ['入らないもの', ['見込みエンジニアと面談の情報', '招待中のエンジニアとエージェント', '現場指定のファイルの中身', 'パスワード', '稼働記録の修正履歴']],
    '列' => ['列の読み方', ['差戻しの間で、現場指定のファイルの無い報告では空', '稼働記録の CSV から', '「有効か」は、エージェントだけ', 'クライアント担当者の CSV にある', '別の道具へ入れるときは外す', 'MID(A2,2,LEN(A2))', '元からのものなので、式を使わずにそのまま写す']],
    'ファイル' => ['ファイルの取り方', ['1つずつ取り出す', '`storage/app/private`']],
    'バックアップ' => ['バックアップとの違い', ['CSV から Tulpa へは戻せない', 'DB とファイルを取る']],
    '記録' => ['誰が取り出したかの記録', ['`LOG_LEVEL` を `error` 以上にすると、この記録は残らず']],
    'やめるとき' => ['Tulpa をやめるとき', ["\n1. ", "\n7. ", '9つの CSV', '画面から写す', 'Tulpa と DB を消す']],
]);

test('[U1] 種類の名前・見出し・ログの文が、実物と合う', function () {
    $labels = [];
    $headings = [];
    foreach (ExportCatalog::all() as $sheet) {
        $labels[] = $sheet->label;
        $headings = [...$headings, ...array_map(fn (ExportColumn $column): string => $column->heading, $sheet->columns)];
    }

    expect(exportGuide('取り出し方'))->toContain('全部で'.count($labels).'つある: '.implode('、', $labels)."\n")
        ->and($headings)->toContain('契約の番号')->toContain('合計（分）')->toContain('登録済みか')->toContain('有効か')
        ->and(RepositoryFiles::contents('app/Actions/ExportData.php'))->toContain("Log::warning('データを書き出した', ['user_id' =>")
        ->and(exportGuide('誰が取り出したかの記録'))->toContain("\nデータを書き出した {\"user_id\":");
});
