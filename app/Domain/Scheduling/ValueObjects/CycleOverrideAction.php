<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

/**
 * Тип ручной правки штампа цикла.
 *
 * move — перенос урока из одного слота в другой;
 * remove — удаление урока из штампа;
 * add — добавление урока в штамп.
 */
enum CycleOverrideAction: string
{
    case Move = 'move';
    case Remove = 'remove';
    case Add = 'add';
}
