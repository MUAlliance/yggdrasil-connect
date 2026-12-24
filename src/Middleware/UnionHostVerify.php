<?php

namespace LittleSkin\YggdrasilConnect\Middleware;

use LittleSkin\YggdrasilConnect\Exceptions\Yggdrasil\ForbiddenOperationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Vectorface\Whip\Whip;
use Log;

class UnionHostVerify {
    
    public function handle($request, \Closure $next)
    {
        // IP verification (Disabled in case of CDN)
        /*
        function binaryip($ip)
        {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $ip = inet_pton($ip);
                $binaryIp = '';
                foreach (str_split($ip) as $char) {
                    $binaryIp .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
                }
            } else {
                $ip = ip2long($ip);
                $binaryIp = str_pad(decbin($ip), 32, '0', STR_PAD_LEFT);
            }
            return $binaryIp;
        }

        $records = dns_get_record(parse_url(option('union_api_root'), PHP_URL_HOST), DNS_A + DNS_AAAA);
        $host = array();
        for ($i = 0; $i < count($records); $i++) {
            if ($records[$i]['type'] == 'A') {
                $host[] = binaryip($records[$i]['ip']);
            }
            if ($records[$i]['type'] == 'AAAA') {
                $host[] = binaryip($records[$i]['ipv6']);
            }
        }
        $whip = new Whip();
        $ip = binaryip($whip->getValidIpAddress());

        if (!in_array($ip, $host)) {
            throw new ForbiddenOperationException("Union host verification failure.");
        }
        */

        // Signature verification
        $signatureV2 = $request->header('X-Message-Signature-V2');
        $timestamp = $request->header('X-Message-Timestamp');
        $nonce = $request->header('X-Message-Nonce');

        if ($timestamp < time() - 10 || $timestamp > time() + 30) {
            Log::channel('ygg')->info("Union host verification failure: Invalid timestamp.");
            throw new ForbiddenOperationException("Union host verification failure.");
        }

        // Verify signature
        $public_key = Http::get(option('union_api_root'))->json('union_host_signature_public_key');

        if ($signatureV2 === null || $signatureV2 === '' || !$this->verifyV2($request, $signatureV2, $public_key, $timestamp, $nonce)) {
            Log::channel('ygg')->info("Union host verification failure: Invalid signature.");
            throw new ForbiddenOperationException("Union host verification failure.");
        }

        // Cache nonce for 60 seconds, atomically to close concurrent replay requests.
        if (!Cache::add('union_host_signature_'.$nonce, $signatureV2, 60)) {
            Log::channel('ygg')->info("Union host verification failure: Invalid nonce.");
            throw new ForbiddenOperationException("Union host verification failure.");
        }

        return $next($request);
    }

    private function verifyV2($request, $signature, $public_key, $timestamp, $nonce) {
        $audience = (string) $request->header('X-Union-Audience', '');
        if ($audience === '') {
            return false;
        }

        $backendCode = $this->getBackendCode();
        if ($backendCode === null || !hash_equals($backendCode, $audience)) {
            $backendCode = $this->getBackendCode(true);
        }
        if ($backendCode === null || !hash_equals($backendCode, $audience)) {
            return false;
        }

        $data = json_encode([
            'bs-union-host-request-v2',
            strtoupper($request->getMethod()),
            $request->getRequestUri(),
            $audience,
            (string) $request->header('Content-Type', ''),
            (string) $timestamp,
            $nonce,
            hash('sha256', $request->getContent()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return openssl_verify($data, base64_decode($signature), $public_key, OPENSSL_ALGO_SHA256) === 1;
    }

    private function getBackendCode($refresh = false) {
        $cachedCode = option('union_backend_code');
        if (!$refresh && is_string($cachedCode) && $cachedCode !== '') {
            return $cachedCode;
        }

        try {
            $response = Http::timeout(5.0)->post(option('union_api_root').'/code', [
                'token' => option('union_member_key'),
            ]);
            if (!$response->ok() || $response->json('success') !== true) {
                return null;
            }

            $code = $response->json('code');
            if (!is_string($code) || $code === '') {
                return null;
            }

            option(['union_backend_code' => $code]);
            return $code;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
