<?php

namespace app\controller;

class UserDigitalOcean extends UserCloud
{
    protected const PROVIDER = 'digitalocean';
    protected const MODEL = \app\model\DigitalOcean::class;
    protected const API = \app\service\DigitalOceanApi::class;
}
