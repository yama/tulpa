<?php

namespace Tests\Support;

/**
 * .env の既定値が共有ホスティングで動く値かを検査する（ExecPlan 006 の Decision Log）。
 *
 * 対象のキーごとに許可した値だけを通し、それ以外（許可外の値・未知の値・キーが無い・2回以上ある・
 * 引用符や行末コメントの付いた値）はすべて違反にする。対象外のキーでも、値が redis なら違反にする
 * （Redis を必須にしない。docs/architecture/hosting-and-operations-constraints.md「3.2」）。
 */
final class HostingEnvDefaults
{
    /** @var array<string, list<string>> */
    public const ALLOWED = [
        'QUEUE_CONNECTION' => ['sync'],
        'CACHE_STORE' => ['file'],
        'SESSION_DRIVER' => ['file', 'database'],
        'BROADCAST_CONNECTION' => ['log', 'null'],
    ];

    /**
     * @return list<string> 違反の一覧。1件ごとに「キー: 理由」
     */
    public static function violations(string $path): array
    {
        if (! is_file($path)) {
            return ["{$path}: ファイルが無い"];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return ["{$path}: 読めない"];
        }

        $violations = [];
        $seen = [];

        foreach ($lines as $number => $line) {
            $lineNo = $number + 1;

            if (! preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=(.*)$/', $line, $m)) {
                continue;
            }

            [$key, $rawValue] = [$m[1], $m[2]];

            if (strcasecmp(trim(trim($rawValue), '"\''), 'redis') === 0) {
                $violations[] = "{$key}: 値に redis を使っている（{$lineNo} 行目）";
            }

            if (! array_key_exists($key, self::ALLOWED)) {
                continue;
            }

            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($seen[$key] > 1) {
                $violations[] = "{$key}: 2回以上ある（{$lineNo} 行目）";

                continue;
            }

            $allowed = self::ALLOWED[$key];
            if ($line !== "{$key}={$rawValue}" || ! in_array($rawValue, $allowed, true)) {
                $violations[] = sprintf(
                    '%s: 許可しない値 %s（%d 行目。許可: %s。KEY=値 の形だけを通す）',
                    $key,
                    var_export($rawValue, true),
                    $lineNo,
                    implode(', ', $allowed),
                );
            }
        }

        foreach (array_keys(self::ALLOWED) as $key) {
            if (! isset($seen[$key])) {
                $violations[] = "{$key}: キーが無い";
            }
        }

        return $violations;
    }
}
