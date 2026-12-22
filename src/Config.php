<?php

namespace App;

/**
 * Konfigürasyon Yöneticisi (.env ve ortam değişkenleri)
 */
class Config
{
    private static ?array $data = null;

    /**
     * .env dosyasının konumu.
     * CONTACT_ENV_FILE ortam değişkeni ile web kökünün dışına taşınabilir.
     */
    public static function envPath(): string
    {
        $custom = getenv('CONTACT_ENV_FILE');
        if ($custom === false || $custom === '') {
            $custom = $_SERVER['CONTACT_ENV_FILE'] ?? '';
        }

        return $custom !== '' ? (string)$custom : dirname(__DIR__) . '/.env';
    }

    /**
     * Log, önbellek ve oturum klasörü.
     * STORAGE_PATH ayarı ile web kökünün dışına taşınabilir.
     */
    public static function storagePath(string $sub = ''): string
    {
        $base = rtrim((string)self::get('STORAGE_PATH', ''), '/');
        if ($base === '') {
            $base = dirname(__DIR__) . '/storage';
        }

        return $sub === '' ? $base : $base . '/' . $sub;
    }

    /**
     * .env dosyasını ve ortam değişkenlerini yükler
     */
    public static function load(string $envPath = ''): void
    {
        if (self::$data !== null) {
            return;
        }

        self::$data = [];

        if (empty($envPath)) {
            $envPath = self::envPath();
        }

        if (is_file($envPath) && is_readable($envPath)) {
            self::$data = self::parse((string)file_get_contents($envPath));
        }
    }

    /**
     * .env içeriğini ayrıştırır.
     * parse_ini_file() tırnaksız değerleri ";" karakterinde kestiği için kullanılmaz.
     */
    public static function parse(string $content): array
    {
        $data = [];
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';' || strpos($line, '=') === false) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $value = trim($value);

            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"(?:\s*[#;].*)?$/', $value, $m)) {
                $value = preg_replace('/\\\\(["\\\\])/', '$1', $m[1]);
            } elseif (preg_match('/^([\'"])(.*)\1$/', $value, $m)) {
                $value = $m[2];
            } else {
                // Tırnaksız değerlerde yalnızca boşluktan sonra gelen # veya ; yorum sayılır
                $value = preg_replace('/(?:^|\s+)[#;].*$/', '', $value, 1);
            }

            $data[trim($key)] = $value;
        }

        return $data;
    }

    /**
     * Değeri .env dosyasına güvenle yazılabilecek biçime getirir
     */
    public static function encodeValue(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value);

        return '"' . addcslashes($value, '"\\') . '"';
    }

    /**
     * Anahtara karşılık gelen değeri döndürür
     */
    public static function get(string $key, $default = null)
    {
        if (self::$data === null) {
            self::load();
        }

        // Önce getenv / $_ENV kontrolü
        $envVal = getenv($key);
        if ($envVal !== false) {
            return $envVal;
        }

        if (isset($_ENV[$key])) {
            return $_ENV[$key];
        }

        return self::$data[$key] ?? $default;
    }

    /**
     * Pozitif tam sayı ayarı (geçersizse varsayılan)
     */
    public static function getInt(string $key, int $default): int
    {
        $value = self::get($key, '');

        return is_numeric($value) && (int)$value >= 0 ? (int)$value : $default;
    }

    /**
     * Telefon alanında hazır gelen ülke (iki harfli ISO kodu, ör. tr, de, us)
     */
    public static function defaultCountry(): string
    {
        $code = strtolower(trim((string)self::get('DEFAULT_COUNTRY', 'tr')));
        $code = $code === 'uk' ? 'gb' : $code;

        return preg_match('/^[a-z]{2}$/D', $code) ? $code : 'tr';
    }

    public static function getBool(string $key, bool $default): bool
    {
        $value = strtolower(trim((string)self::get($key, $default ? 'true' : 'false')));

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
