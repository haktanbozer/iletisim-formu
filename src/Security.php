<?php

namespace App;

/**
 * Güvenlik ve Doğrulama Katmanı
 * (CSRF, Rate Limiting, Honeypot, Güvenli IP, PHP 8.2+ Sanitization)
 */
class Security
{
    /**
     * Cloudflare'in yayımladığı IP aralıkları (https://www.cloudflare.com/ips/)
     */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * Sayfaya özel güvenlik başlıklarını gönderir
     */
    public static function sendHeaders(bool $allowTurnstile = false): void
    {
        $cf = $allowTurnstile ? ' https://challenges.cloudflare.com' : '';

        header_remove('X-Powered-By');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'{$cf}; style-src 'self'; "
            . "img-src 'self' data:; font-src 'self'; connect-src 'self'; worker-src 'self' blob:; "
            . ($allowTurnstile ? "frame-src{$cf}; " : '')
            . "form-action 'self'; base-uri 'none'; frame-ancestors 'self'");
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=15552000');
        }
    }

    /**
     * Klasörü yalnızca sunucu kullanıcısının erişebileceği şekilde oluşturur
     */
    public static function ensureDir(string $dir): bool
    {
        return is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir);
    }

    /**
     * Güvenli oturum başlatır
     */
    public static function initSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            // cPanel paylaşımlı hostinglerde varsayılan /var/cpanel/... yolu eksik olabiliyor.
            // Bu durumda projemizdeki güvenli storage/sessions veya sunucu /tmp dizinine yönlendiriyoruz.
            $currentSavePath = session_save_path();
            if (empty($currentSavePath) || !@is_dir($currentSavePath) || !@is_writable($currentSavePath)) {
                $customSessionPath = Config::storagePath('sessions');
                if (self::ensureDir($customSessionPath) && @is_writable($customSessionPath)) {
                    session_save_path($customSessionPath);
                    // Bu klasörü sistemin temizlik görevi bilmez; eski oturumları PHP temizlesin
                    ini_set('session.gc_probability', '1');
                    ini_set('session.gc_divisor', '100');
                } elseif (@is_dir(sys_get_temp_dir()) && @is_writable(sys_get_temp_dir())) {
                    session_save_path(sys_get_temp_dir());
                }
            }

            ini_set('session.use_strict_mode', '1');
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '',
                'secure' => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax'
            ]);

            @session_start();
        }
    }

    /**
     * CSRF Token oluşturur veya mevcut olanı döndürür
     */
    public static function getCsrfToken(): string
    {
        self::initSession();

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    /**
     * CSRF Token'ı doğrular
     */
    public static function validateCsrfToken(?string $token): bool
    {
        self::initSession();

        if (empty($token) || empty($_SESSION['csrf_token'])) {
            return false;
        }

        return hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Honeypot (bot tuzağı) alanını kontrol eder.
     * Alan doluysa istek bir bot tarafından yapılmıştır.
     */
    public static function validateHoneypot(array $postData, string $field = 'website'): bool
    {
        return empty($postData[$field]);
    }

    /**
     * Güvenli istemci IP adresini tespit eder (Spoofing önlemi).
     * Proxy başlıklarına yalnızca bağlantı güvenilir bir proxy'den geliyorsa bakılır.
     */
    public static function getClientIp(): string
    {
        $remote = self::remoteAddr();

        if (self::ipInRanges($remote, self::CLOUDFLARE_RANGES) || self::ipInRanges($remote, self::trustedProxies())) {
            $cfIp = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if (self::ipInRanges($remote, self::CLOUDFLARE_RANGES) && filter_var($cfIp, FILTER_VALIDATE_IP)) {
                return $cfIp;
            }

            // Sağdan sola: güvenilir olmayan ilk adres gerçek istemcidir
            $chain = array_reverse(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
            foreach ($chain as $hop) {
                $hop = trim($hop);
                if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                    break;
                }
                if (self::ipInRanges($hop, self::CLOUDFLARE_RANGES) && filter_var($cfIp, FILTER_VALIDATE_IP)) {
                    return $cfIp;
                }
                if (!self::ipInRanges($hop, self::trustedProxies())) {
                    return $hop;
                }
            }
        }

        return $remote;
    }

    private static function remoteAddr(): string
    {
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }

    private static function trustedProxies(): array
    {
        return array_filter(array_map('trim', explode(',', (string)Config::get('TRUSTED_PROXIES', ''))));
    }

    /**
     * Bağlantının HTTPS olup olmadığı (güvenilir proxy arkasında X-Forwarded-Proto dahil)
     */
    public static function isHttps(): bool
    {
        if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
            return true;
        }

        return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            && self::ipInRanges(self::remoteAddr(), array_merge(self::CLOUDFLARE_RANGES, self::trustedProxies()));
    }

    /**
     * IP adresinin verilen CIDR aralıklarından birinde olup olmadığı (IPv4 / IPv6)
     */
    public static function ipInRanges(string $ip, array $ranges): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        foreach ($ranges as $range) {
            $parts = explode('/', $range, 2);
            $netBin = @inet_pton($parts[0]);
            if ($netBin === false || strlen($netBin) !== strlen($ipBin)) {
                continue;
            }

            $max = strlen($netBin) * 8;
            if (isset($parts[1]) && (!ctype_digit($parts[1]) || (int)$parts[1] > $max)) {
                continue;
            }
            $bits  = isset($parts[1]) ? (int)$parts[1] : $max;
            $bytes = intdiv($bits, 8);
            $rest  = $bits % 8;

            if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rate limit için istemci anahtarı.
     * IPv6 kullanıcıları genelde bütün bir /64 bloğuna sahip olduğundan blok bazında sayılır.
     */
    public static function rateLimitKey(string $ip): string
    {
        $bin = @inet_pton($ip);

        return ($bin !== false && strlen($bin) === 16) ? bin2hex(substr($bin, 0, 8)) . '::/64' : $ip;
    }

    /**
     * Rate Limiting (İstek Sınırlandırma):
     * Belirli bir anahtarın süre içinde maksimum istek sayısını aşmasını engeller.
     *
     * Okuma ve yazma tek bir kilit altında yapılır (paralel istekler sınırı aşamaz).
     * Kayıtlar 256 dosyaya dağıtılır, böylece istekler birbirini bekletmez.
     *
     * @param string $key Benzersiz anahtar (ör. "send:1.2.3.4")
     * @param int $maxAttempts İzin verilen maksimum istek
     * @param int $decaySeconds Pencere süresi (saniye)
     * @return array ['allowed' => bool, 'retry_after' => int]
     */
    public static function checkRateLimit(string $key, int $maxAttempts = 4, int $decaySeconds = 300): array
    {
        $dir  = Config::storagePath('cache/rate');
        $hash = hash('sha256', $key);
        $fp   = self::ensureDir($dir) ? @fopen($dir . '/' . substr($hash, 0, 2) . '.json', 'c+') : false;

        if ($fp === false || !flock($fp, LOCK_EX)) {
            // Depolama bozuksa formu tamamen kapatma, ama yöneticinin görmesini sağla
            error_log('İletişim formu: rate limit kaydı yazılamıyor (' . $dir . ')');
            return ['allowed' => true, 'retry_after' => 0];
        }

        try {
            $now  = time();
            $data = json_decode((string)stream_get_contents($fp), true);
            $data = is_array($data) ? $data : [];

            // Süresi dolmuş kayıtları temizle (kayıt: bitiş zamanları listesi)
            foreach ($data as $k => $expiries) {
                $data[$k] = array_values(array_filter((array)$expiries, function ($exp) use ($now) {
                    return $exp > $now;
                }));
                if (!$data[$k]) {
                    unset($data[$k]);
                }
            }

            $current = $data[$hash] ?? [];
            if (count($current) >= $maxAttempts) {
                return ['allowed' => false, 'retry_after' => max(1, min($current) - $now)];
            }

            $current[]   = $now + $decaySeconds;
            $data[$hash] = $current;

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, json_encode($data));
            fflush($fp);

            return ['allowed' => true, 'retry_after' => 0];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Form alanını metin olarak okur; dizi gibi beklenmeyen türleri boş sayar
     */
    public static function input(array $source, string $key): string
    {
        $value = $source[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Çok satırlı metni temizler: geçersiz UTF-8 ve görünmeyen kontrol karakterleri.
     * HTML etiketleri silinmez ("<5000 TL" gibi metinler kaybolmasın);
     * güvenlik, çıktı anında htmlspecialchars() ile sağlanır.
     */
    public static function sanitizeText(?string $value): string
    {
        $cleaned = mb_scrub((string)$value, 'UTF-8');
        $cleaned = str_replace(["\r\n", "\r"], "\n", $cleaned);
        $cleaned = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $cleaned);

        return trim($cleaned);
    }

    /**
     * Tek satırlık metni temizler (satır sonları boşluğa çevrilir)
     */
    public static function sanitizeString(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::sanitizeText($value)));
    }

    /**
     * Telefon numarasını "+905321112233" biçimine getirir.
     *
     * @return string|null Boş bırakılmışsa (veya yalnızca ülke kodu varsa) '', geçersizse null
     */
    public static function normalizePhone(string $phone): ?string
    {
        if ($phone === '') {
            return '';
        }
        if (!preg_match('/^[+\d\s\-().]+$/', $phone)) {
            return null;
        }

        $digits = preg_replace('/^00/', '', preg_replace('/\D+/', '', $phone));
        if (strlen($digits) <= 3) {
            return '';
        }

        // Türkiye: 10 hane veya 444'lü 7 haneli kurumsal numara
        if (strpos($digits, '90') === 0) {
            return preg_match('/^90(?:[2-9]\d{9}|444\d{4})$/', $digits) ? '+' . $digits : null;
        }

        // Diğer ülkeler: uluslararası (E.164) uzunluk sınırları, ülke kodu 0 ile başlamaz
        return preg_match('/^[1-9]\d{6,14}$/', $digits) ? '+' . $digits : null;
    }

    /**
     * Cloudflare Turnstile token doğrulaması (Opsiyonel)
     */
    public static function verifyTurnstile(?string $turnstileToken, string $secretKey, string $ip): bool
    {
        if (empty($secretKey)) {
            return true; // Secret tanımlı değilse adımı atla
        }

        if (empty($turnstileToken)) {
            return false;
        }

        $verifyUrl = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
        $postData = http_build_query([
            'secret' => $secretKey,
            'response' => $turnstileToken,
            'remoteip' => $ip
        ]);

        $options = [
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($postData) . "\r\n",
                'content' => $postData,
                'timeout' => 5
            ]
        ];

        $context  = stream_context_create($options);
        $response = @file_get_contents($verifyUrl, false, $context);

        if ($response === false) {
            return false;
        }

        $result = json_decode($response, true);
        return !empty($result['success']);
    }

    /**
     * Geçici / Kullan-at (Disposable) e-posta adreslerini kontrol eder
     */
    public static function isDisposableEmail(string $email): bool
    {
        $domain = strtolower(substr(strrchr($email, "@") ?: '', 1));
        if (empty($domain)) {
            return false;
        }

        // Popüler geçici / sahte e-posta alan adları listesi
        $disposableDomains = [
            'tempmail.com', 'temp-mail.org', '10minutemail.com', '10minutemail.net',
            'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'guerrillamail.org',
            'throwawaymail.com', 'yopmail.com', 'yopmail.net', 'yopmail.fr',
            'trashmail.com', 'trashmail.net', 'trashmail.me', 'sharklasers.com',
            'dispostable.com', 'getairmail.com', 'mohmal.com', 'mohmal.im',
            'fakeinbox.com', 'generator.email', 'mytemp.email', 'crazymailing.com',
            'minuteinbox.com', 'burnermail.io', 'maildrop.cc', 'tempail.com',
            'nada.ltd', 'inboxkitten.com', 'getnada.com', 'emailondeck.com',
            'tempmailaddress.com', 'harakirimail.com', 'fakemailgenerator.com'
        ];

        return in_array($domain, $disposableDomains, true);
    }

    /**
     * E-posta alan adına ait geçerli bir MX veya A DNS kaydı olup olmadığını denetler
     */
    public static function hasValidMxRecord(string $email): bool
    {
        $domain = substr(strrchr($email, "@") ?: '', 1);
        if (empty($domain)) {
            return false;
        }

        // DNS sorgu fonksiyonu mevcutsa kontrol et
        if (function_exists('checkdnsrr')) {
            // Önce MX kaydı ara, bazı küçük domainler için A kaydı da geçerli olabilir
            return checkdnsrr($domain, 'MX') || checkdnsrr($domain, 'A');
        }

        return true; // Fonksiyon yoksa engelleme yapma
    }
}

