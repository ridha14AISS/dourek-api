<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** يمنع التعديل والحذف الجماعيين اللذين لا يمرّان بأحداث الموديل */
class AppendOnlyBuilder extends Builder
{
    public function update(array $values)
    {
        throw new LogicException('سجل النشاط لا يُعدَّل.');
    }

    public function delete()
    {
        throw new LogicException('سجل النشاط لا يُحذف.');
    }

    public function forceDelete()
    {
        throw new LogicException('سجل النشاط لا يُحذف.');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('سجل النشاط لا يُعدَّل.');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new LogicException('سجل النشاط لا يُعدَّل.');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new LogicException('سجل النشاط لا يُعدَّل.');
    }
}
