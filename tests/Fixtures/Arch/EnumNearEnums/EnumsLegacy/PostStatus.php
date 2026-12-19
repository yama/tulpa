<?php

namespace Tests\Fixtures\Arch\EnumNearEnums\EnumsLegacy;

// 違反: Enums で始まる別の名前空間（EnumsLegacy）に置いた Enum（規則「Enum は Enums の名前空間にだけ置く」）
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
