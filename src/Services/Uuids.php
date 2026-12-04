<?php

namespace Exceedone\Exment\Services;


trait Uuids
{
    /**
     * Boot function from laravel.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            if (is_null($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = make_uuid();
            }
        });
    }
}
