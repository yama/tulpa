<?php

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;

use function Pest\Laravel\call;
use function Pest\Laravel\get;

/**
 * 入力の誤りで戻る前に、別の画面を開いたときの、欄と誤りの文を見る（App\View\OldInputScreen）
 */
final class OldInputScreens
{
    /**
     * 画面の欄（名前 => 値）と、誤りの文。CSRF の印・送信の方法・1回だけ受け付ける印は、画面を開くたびに変わるか入力でないので除く
     *
     * @return array{array<string, string>, list<string>}
     */
    public static function shown(string $url): array
    {
        return self::read((string) get($url)->assertOk()->getContent());
    }

    /**
     * @return array{array<string, string>, list<string>}
     */
    public static function read(string $html): array
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
        $xpath = new DOMXPath($document);
        $fields = [];
        foreach ($xpath->query('//*[self::input or self::textarea or self::select][@name]') ?: [] as $field) {
            if (! $field instanceof DOMElement || in_array($field->getAttribute('name'), ['_token', '_method', 'form_key'], true)) {
                continue;
            }
            $fields[$field->getAttribute('name')] = match ($field->nodeName) {
                'textarea' => $field->textContent,
                'select' => ($xpath->query('.//option[@selected]/@value', $field) ?: null)?->item(0)->nodeValue ?? '',
                default => $field->getAttribute('type') === 'checkbox' ? ($field->hasAttribute('checked') ? 'checked' : '') : $field->getAttribute('value'),
            };
        }
        $errors = [];
        foreach ($xpath->query('//*[@role="alert"]') ?: [] as $error) {
            $errors[] = trim((string) $error->nodeValue);
        }

        return [$fields, $errors];
    }

    /**
     * 画面の欄に、別の画面から来たと分かる値を1つずつ付ける。選択欄は、今と違う選択肢にする（選べない値では、出しても見た目が変わらない）
     *
     * @param  array<string, string>  $fields  画面の欄（名前 => 値）
     * @return array<string, string>
     */
    public static function foreignInput(string $html, array $fields, string $mark): array
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
        $input = array_fill_keys(array_keys($fields), $mark);
        foreach ((new DOMXPath($document))->query('//select[@name]//option') ?: [] as $option) {
            $select = $option->parentNode;
            while ($select instanceof DOMElement && $select->nodeName !== 'select') {
                $select = $select->parentNode;
            }
            if ($option instanceof DOMElement && $select instanceof DOMElement && ! in_array($option->getAttribute('value'), ['', $fields[$select->getAttribute('name')]], true)) {
                $input[$select->getAttribute('name')] = $option->getAttribute('value');
            }
        }

        return $input;
    }

    /**
     * 送ると $screen へ戻る誤りになる入力について、次の2つを確かめる。
     * - 戻る前に $others を開くと、どれも、誤りの無いときと同じ欄が出て、誤りの文が出ない
     * - そのまま $screen へ戻ると、入力と誤りの文が残る
     *
     * @param  array<string, string|UploadedFile>  $input
     * @param  list<string>  $others
     * @param  list<string>  $dropped  元の画面にも戻さない欄（合言葉など）。空で出ることを確かめる
     */
    public static function assertKeptOnlyOn(string $screen, string $method, string $action, array $input, string $message, array $others, array $dropped = []): void
    {
        $fields = array_filter($input, is_string(...));
        $submit = function () use ($screen, $method, $action, $fields, $input): void {
            // 直前に開いた画面（別の画面）ではなく、送った画面へ戻る。Referer は付けない
            call($method, $action, $fields, [], array_diff_key($input, $fields))->assertRedirect(url($screen));
        };

        foreach ($others as $other) {
            $usual = self::shown($other);
            expect($usual[0])->not->toBe([], "{$other} に欄が無く、確かめたことにならない");
            $submit();
            expect(self::shown($other))->toBe($usual, $other);
        }

        $submit();
        [$shown, $errors] = self::shown($screen);
        // 画面を開いた時点の印（opened_…）を戻すかは、画面ごとに違う
        $kept = array_filter(array_intersect_key($fields, $shown), fn (string $name): bool => ! str_starts_with($name, 'opened_'), ARRAY_FILTER_USE_KEY);
        foreach ($dropped as $name) {
            expect($shown[$name] ?? null)->toBe('', "{$name} が欄に戻っている");
            unset($kept[$name]);
        }
        expect($kept)->not->toBe([])
            ->and(array_intersect_key($shown, $kept))->toEqual($kept)
            ->and($errors)->toContain($message);
    }
}
