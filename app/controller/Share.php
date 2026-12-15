<?php

namespace app\controller;

use app\model\Share as ShareModel;
use app\service\CloudToken;

class Share
{
    public function getShare()
    {
        try {
            $token = input('get.token/s', '');
            if (request()->method() !== 'GET' || !ShareModel::validToken($token)
                || request()->header('Purpose') === 'prefetch' || request()->header('Sec-Purpose') === 'prefetch') {
                throw new \InvalidArgumentException();
            }
            $share = ShareModel::where('token', $token)->find();
            if (!$share || !$share->available(time()) || !hash_equals((string) $share->token, $token)
                || !\app\model\User::where('id', $share->user_id)->where('status', 1)->find()) {
                throw new \InvalidArgumentException();
            }
            $set = json_decode(CloudToken::open($share->content, 'share:' . $token), true, 16, JSON_THROW_ON_ERROR);
            if (!$set || !is_array($set)) {
                throw new \InvalidArgumentException();
            }
            // Only the winner of this conditional update may return the credentials.
            // Authenticate/decrypt first so a missing key cannot consume a valid ticket.
            $now = time();
            $updated = ShareModel::where('id', $share->id)->where('token', $token)->where('is_use', 0)
                ->where('created_at', '>', $now - ShareModel::TTL)->where('created_at', '<=', $now)
                ->update(['is_use' => 1, 'content' => '']);
            if ($updated !== 1) {
                throw new \InvalidArgumentException();
            }
            $reply = json(['msg' => 'ok', 'count' => count($set), 'content' => $set]);
        } catch (\Throwable $e) {
            $reply = json(['msg' => 'Invalid link credentials.'], 404);
        }
        return $reply->header(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
