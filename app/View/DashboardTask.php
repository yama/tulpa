<?php

namespace App\View;

/**
 * ダッシュボードに出す対応の1種類（ExecPlan 039 U1）。key は、中身のビュー（agent/dashboard/ の下）の名前と、まとめから移る先の id を兼ねる
 */
final readonly class DashboardTask
{
    /**
     * @param  ?string  $count  単位の付いた件数（「3件」）。数の無い種類は null
     * @param  array<string, mixed>  $data  中身のビューへ渡す値
     */
    public function __construct(public string $key, public string $heading, public ?string $count, public array $data) {}

    /** まとめに並べる文 */
    public function summary(): string
    {
        return $this->count === null ? $this->heading : "{$this->heading} {$this->count}";
    }
}
