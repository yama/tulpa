<?php

namespace App\Http\Controllers\Agent;

use App\Actions\StoredFileDownload;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * エージェントとオーナーが、見込みエンジニアに添えられたスキルシートか職務経歴書を取り出す（ExecPlan 031 U1。access-control-and-roles.md「6.13」）。
 *
 * 取り出せるのは、見込みの登録内容を見られる人（EngineerLeadPolicy::view）。どのファイルかは受け取らず、見込みの1件だけを返す
 * （ほかの見込みのファイルを指す方法を持たない）。ファイルの無い見込みは、無い見込みと同じ 404
 */
final class EngineerLeadFileController extends Controller
{
    public function __invoke(EngineerLead $engineerLead): StreamedResponse
    {
        Gate::authorize('view', $engineerLead);
        $file = $engineerLead->file()->firstOrFail(['id', 'name', 'path', 'type', 'size']);
        $response = StoredFileDownload::response(
            EngineerLeadFile::DISK, $file->path, $file->size, $file->type->mimeType(), $file->name, "engineer-lead-{$engineerLead->id}.{$file->type->value}",
        );

        if ($response === null) {
            Log::error('見込みエンジニアのファイルを、保存した場所から元のまま読めない', ['engineer_lead_id' => $engineerLead->id, 'engineer_lead_file_id' => $file->id]);
            abort(500);
        }

        return $response;
    }
}
