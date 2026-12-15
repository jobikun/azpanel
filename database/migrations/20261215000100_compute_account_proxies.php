<?php

use think\migration\Migrator;

class ComputeAccountProxies extends Migrator
{
    public function change(): void
    {
        foreach (['aws', 'azure'] as $name) {
            $table = $this->table($name);
            if (!$table->hasColumn('proxy_id')) {
                $table->addColumn('proxy_id', 'integer', [
                    'default' => 0,
                    'comment' => 'Account proxy (0 = direct, -1 = default pool)',
                ])->update();
            }
        }
    }
}
