<?php

namespace app\controller;

class UserLinode extends UserCloud
{
    protected const PROVIDER = 'linode';
    protected const MODEL = \app\model\Linode::class;
    protected const API = \app\service\LinodeApi::class;
}
