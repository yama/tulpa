<?php

namespace App\Http\Controllers;

use App\Actions\IssuedInvitation;
use App\Actions\SendInvitationMail;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\OneTimeForm;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * 招待の入力の画面と、送信への応答。どの種類の招待のコントローラーも使う（access-control-and-roles.md「6.7」）。
 * 権限と、相手（見込み・会社・担当者）は、呼ぶ側が先に確かめる
 *
 * - 登録リンクは、送信への応答の画面にそのまま出す。ほかの画面のように保存の後に別の画面へ送ると、元の値をセッションに入れることになり、
 *   セッションを DB に置く構成では DB に残る（ExecPlan 023 の Decision Log）
 * - 応答の画面を読み込み直すと同じ送信がもう一度届くので、送信は画面を開くたびに1回だけ受け付ける（OneTimeForm）。招待の有無では
 *   見分けられない（取り消した後だと、取り消したはずの招待がもう一度できる）
 * - 登録リンクを出せない設定では、入力欄の代わりに理由を出す（LinkIssuance）
 * - 招待が確定した後に、登録リンクを本人へメールで送り、結果を同じ画面に出す（SendInvitationMail。access-control-and-roles.md「6.17」）
 */
trait IssuesInvitations
{
    /**
     * 招待の入力の画面。「戻る」で、使い終えた印の入った画面が出ないよう、残させない
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    private static function invitationForm(Request $request, LinkIssuance $links, MailSettings $mail, string $view, array $data = []): Response
    {
        return response()->view($view, [
            ...$data,
            'linkRefusal' => $links->refusal(),
            'mailRefusals' => $mail->refusals(),
            'formKey' => OneTimeForm::open($request->session()),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * 招待を発行し、登録リンクをメールで送って、登録リンクの画面を返す。ほかの例外は、呼ぶ側が受ける
     *
     * @param  string  $form  入力の画面の URL。断ったときの戻り先
     * @param  Closure(): RedirectResponse  $resent  既に受け付けた送信か、古い画面からの送信への応答（誤りをセッションに入れるので、要るときだけ作る）
     * @param  Closure(string, string): IssuedInvitation  $issue  氏名とメールアドレスを受け取る。戻った時点で、招待が確定している
     *
     * @param-immediately-invoked-callable $issue
     *
     * @throws ValidationException 招待できないメールアドレス
     */
    private static function issueInvitation(Request $request, SendInvitationMail $mail, string $form, Closure $resent, Closure $issue): Response|RedirectResponse
    {
        $formKey = $request->input(OneTimeForm::FIELD);

        if (! OneTimeForm::isOpen($request->session(), $formKey)) {
            return $resent();
        }

        try {
            $issued = $issue($request->string('name')->value(), $request->string('email')->value());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の画面に出る
            return redirect($form);
        } catch (InvitationRefusedException $exception) {
            throw ValidationException::withMessages(['email' => $exception->getMessage()])->redirectTo($form);
        }

        OneTimeForm::close($request->session(), $formKey);

        return response()->view('agent.invitations.issued', ['issued' => $issued, 'mail' => $mail->handle($issued)], headers: ['Cache-Control' => 'no-store']);
    }
}
