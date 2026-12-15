<?php

use think\migration\Migrator;

class DigitalOceanAccountTable extends Migrator
{
    public function change(): void
    {
        $this->table('digital_ocean_account')
            ->addColumn('user_id', 'integer')
            ->addColumn('label', 'string', ['limit' => 128])
            ->addColumn('token', 'text')
            ->addColumn('proxy_id', 'integer', ['default' => 0])
            ->addColumn('email', 'string', ['limit' => 255, 'default' => ''])
            ->addColumn('username', 'string', ['limit' => 255, 'default' => '', 'comment' => 'Team or account UUID'])
            ->addColumn('mark', 'text', ['null' => true])
            ->addColumn('disable', 'integer', ['default' => 0])
            ->addColumn('created_at', 'integer')
            ->addColumn('updated_at', 'integer')
            ->addIndex(['user_id', 'disable'])
            ->create();
    }
}
