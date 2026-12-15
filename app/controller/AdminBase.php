<?php

namespace app\controller;

use think\exception\HttpResponseException;

class AdminBase extends UserBase
{
    public function initialize()
    {
        parent::initialize();
        if ((int) session('is_admin') !== 1) {
            throw new HttpResponseException(redirect('/user'));
        }
    }
}
