<?php

namespace Tests\Fixtures\Arch\EnumOutside\Support;

// 違反: Enums の外に置いた Enum（規則「Enum は Enums の名前空間にだけ置く」）
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
