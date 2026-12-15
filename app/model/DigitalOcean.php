<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

class DigitalOcean extends Model
{
    protected $pk = 'id';
    protected $table = 'digital_ocean_account';
    protected $hidden = ['token'];
}
