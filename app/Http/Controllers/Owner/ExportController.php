<?php

namespace App\Http\Controllers\Owner;

use App\Actions\ExportData;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Export\ExportCatalog;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * オーナーが、業務のデータを種類ごとの CSV で取り出す（ExecPlan 042。access-control-and-roles.md「6.23」）
 */
final class ExportController extends Controller
{
    public function index(): View
    {
        Gate::authorize('exportData', User::class);

        return view('owner.exports.index', ['sheets' => ExportCatalog::all()]);
    }

    public function store(#[CurrentUser] User $owner, string $type, ExportData $export): StreamedResponse
    {
        Gate::authorize('exportData', User::class);
        $csv = $export->handle($owner, ExportCatalog::find($type) ?? abort(404));

        return new StreamedResponse(function () use ($csv): void {
            fpassthru($csv->stream);
            fclose($csv->stream);
        }, headers: [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $csv->name, $csv->fallbackName),
            // 通信が途中で切れたことに、ブラウザが気づけるようにする。これを付けた応答は、PHP の設定（zlib.output_compression）でも圧縮されない
            'Content-Length' => (string) $csv->bytes,
            // ルートのグループの指定は GET にだけ付く。no-transform は、途中のサーバーにも圧縮させない
            'Cache-Control' => 'no-store, private, no-transform',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
