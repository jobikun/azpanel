<?php

namespace app\model;

use think\Model;

class Gcp extends Model
{
    protected $name = 'gcp_account';
    protected $hidden = ['credentials'];
}
