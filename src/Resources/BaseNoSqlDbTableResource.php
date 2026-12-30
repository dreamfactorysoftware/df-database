<?php

namespace DreamFactory\Core\Database\Resources;

abstract class BaseNoSqlDbTableResource extends BaseDbTableResource
{
    /**
     * {@inheritdoc}
     */
    protected static function readsLikeSql()
    {
        return false;
    }
}
