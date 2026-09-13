<?php

use think\migration\Migrator;

class GcpAccountTable extends Migrator
{
    public function change(): void
    {
        $this->table('gcp_account')
            ->addColumn('user_id', 'integer')
            ->addColumn('name', 'string', ['limit' => 128])
            ->addColumn('project_id', 'string', ['limit' => 64])
            ->addColumn('client_email', 'string', ['limit' => 255])
            ->addColumn('credentials', 'text', ['comment' => 'Service account JSON; never exposed to views'])
            ->addColumn('mark', 'string', ['limit' => 255, 'default' => ''])
            ->addColumn('proxy_id', 'integer', ['default' => 0])
            ->addColumn('created_at', 'integer', ['default' => 0])
            ->addColumn('updated_at', 'integer', ['default' => 0])
            ->addIndex(['user_id'])
            ->addIndex(['user_id', 'project_id', 'client_email'], ['unique' => true, 'name' => 'uniq_user_gcp_project_service'])
            ->create();
    }
}
