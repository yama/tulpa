<?php

namespace App\View;

use Illuminate\Contracts\Validation\Validator;

/**
 * 入力の誤りで、いつも決まった画面へ戻す FormRequest が使う。戻る先の画面を、直前の入力の持ち主として覚える（OldInputScreen）。
 *
 * 検査の前に覚えるので、検査の誤りでも、検査の後にコントローラーが入力を持って戻すとき（withInput() と ValidationException）でも、
 * 呼び忘れが無い。どれも getRedirectUrl() の画面へ戻すこと。戻る先の画面は OldInputScreen::keepOnlyFor() を呼ぶ
 */
trait ReturnsToOwnScreen
{
    abstract protected function getRedirectUrl(): string;

    /**
     * 権限の判定の後、検査の前に呼ばれる
     */
    protected function getValidatorInstance(): Validator
    {
        OldInputScreen::remember($this, $this->getRedirectUrl());

        return parent::getValidatorInstance();
    }
}
