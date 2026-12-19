<?php

namespace Tests\Fixtures\Arch\StaticEventRegistration\Models;

use Illuminate\Database\Eloquent\Model;

// モデルの外でのイベントの登録の違反のフィクスチャが使うモデル（モデル自身は違反しない）
class Post extends Model {}
