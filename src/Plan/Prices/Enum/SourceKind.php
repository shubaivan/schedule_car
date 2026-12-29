<?php

namespace App\Plan\Prices\Enum;

enum SourceKind: string
{
    /** Публічні сторінки сайту, раз на тиждень (`plan:prices:collect`). */
    case Crawl = 'crawl';
    /** Лише завантажений файл прайсу (сайт закритий від автоматичного читання). */
    case Import = 'import';
}
