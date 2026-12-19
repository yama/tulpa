<?php

namespace Tests\Fixtures\Arch\Clean\Enums;

// 対照: Enums の名前空間に置いた Enum
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
