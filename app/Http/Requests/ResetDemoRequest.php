<?php

namespace App\Http\Requests;

use App\Models\DemoRun;
use App\View\ReturnsToOwnScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * デモのリセットの入力（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。消えることを確かめた印と、画面に出した件数の目印だけを受け取る。
 * 権限は入力の検査の前に Policy で判定する（オーナーだけ）。リセットしてよいかは、操作（ResetDemo）が確かめる
 */
final class ResetDemoRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 消えることを確かめた印の欄 */
    public const CONFIRMED = 'confirmed';

    /** 画面に出した件数の目印の欄 */
    public const SEEN = 'seen';

    public function authorize(): Response
    {
        return Gate::inspect('deleteAny', DemoRun::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [self::CONFIRMED => ['accepted']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [self::CONFIRMED.'.accepted' => '消えることを確かめて、印を付けてください。まだ何も消していません。'];
    }

    /**
     * 画面に出した件数の目印。欄が無い・文字でない送信は、どの件数とも合わない空にする
     */
    public function seen(): string
    {
        $seen = $this->input(self::SEEN);

        return is_string($seen) ? $seen : '';
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）
     */
    protected function getRedirectUrl(): string
    {
        return route('owner.demo.show');
    }
}
