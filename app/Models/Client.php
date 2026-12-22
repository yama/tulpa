<?php

namespace App\Models;

use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

// クライアント（取引先企業）。MVP は企業の基本情報と担当者の結び付けだけを持つ（data-model.md「3.2」）
#[Fillable(['name', 'address', 'notes'])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    /**
     * クライアント担当者
     *
     * @return HasMany<ClientContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    /**
     * 案件
     *
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * 案件を通した契約（クライアント詳細から契約履歴を辿る。project-contract-lifecycle.md「7」。ExecPlan 011 U4）
     *
     * @return HasManyThrough<Contract, Project, $this>
     */
    public function contracts(): HasManyThrough
    {
        return $this->hasManyThrough(Contract::class, Project::class);
    }
}
