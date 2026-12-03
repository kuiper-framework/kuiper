<?php

/*
 * 阿里云 IP 归属地接口的本地桩（复刻 minikube 实验 aliyun-ip-mock 的 nginx 行为）.
 *
 * GET /iplocaltion?ip=<x>：
 *  - 私有网段（192.168.x / 10.x / 172.16-31.x）→ {"code":102}
 *  - 其余 → {"code":100,"result":{固定完整字段}}
 *
 * 用 php -S 起为 router 脚本：php -S 127.0.0.1:<port> mock-aliyun-ip.php
 */

declare(strict_types=1);

$ip = (string) ($_GET['ip'] ?? '');
header('Content-Type: application/json');

$private = preg_match('/^192\.168\./', $ip)
    || preg_match('/^10\./', $ip)
    || preg_match('/^172\.(1[6-9]|2[0-9]|3[01])\./', $ip);

if ($private) {
    echo '{"code":102}';

    return;
}

echo '{"code":100,"result":{"nation":"中国","province":"浙江省","city":"杭州市","district":"西湖区","lng":120.13,"lat":30.26,"adcode":"330100"}}';
