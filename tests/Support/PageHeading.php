<?php

namespace Tests\Support;

/**
 * 画面の HTML に、本文の枠（main）と見出し（h1）が1つずつあり、見出しがエスケープした文字であることを確かめる
 * （ExecPlan 008 U2 の ScreenTest から移した。ExecPlan 011 U2 で ClientScreenTest と共用する）。Pest のテストの中からだけ呼べる
 */
final class PageHeading
{
    public static function assertOne(string $html, string $heading): void
    {
        expect(substr_count($html, '<main'))->toBe(1)
            ->and(substr_count($html, '<h1'))->toBe(1)
            ->and($html)->toMatch('#<h1[^>]*>'.preg_quote(e($heading), '#').'</h1>#');
    }
}
