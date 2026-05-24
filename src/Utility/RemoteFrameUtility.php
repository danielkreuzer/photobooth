<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\LoggerService;

class RemoteFrameUtility
{
    public const CACHE_TTL = 3600;
    protected const CACHE_SUBDIR = 'remote-frames';

    public static function resolve(string $localPath, string $remoteUrl, string $cacheKey): string
    {
        $remoteUrl = trim($remoteUrl);
        if ($remoteUrl === '') {
            return $localPath;
        }

        $cached = self::download($remoteUrl, $cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        return $localPath;
    }

    public static function resolveForUrl(string $localPath, string $remoteUrl, string $cacheKey): string
    {
        $cachedAbsolute = self::resolve($localPath, $remoteUrl, $cacheKey);
        if ($cachedAbsolute === $localPath || $cachedAbsolute === '') {
            return $localPath;
        }

        $rootPath = PathUtility::getRootPath();
        if (str_starts_with($cachedAbsolute, $rootPath)) {
            return PathUtility::getPublicPath(substr($cachedAbsolute, strlen($rootPath)));
        }

        return $cachedAbsolute;
    }

    protected static function download(string $remoteUrl, string $cacheKey): ?string
    {
        $cacheDir = self::cacheDir();
        if ($cacheDir === null) {
            return null;
        }

        $remoteUrl = self::normalizeOneDriveUrl($remoteUrl);
        $extension = self::extensionFromUrl($remoteUrl);
        $cachePath = $cacheDir . DIRECTORY_SEPARATOR . self::sanitizeKey($cacheKey) . '.' . $extension;
        $metaPath = $cachePath . '.meta';

        if (self::isCacheFresh($cachePath, $metaPath, $remoteUrl)) {
            return $cachePath;
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 15,
                'follow_location' => 1,
                'max_redirects' => 5,
                'header' => "User-Agent: Photobooth-RemoteFrame/1.0\r\n",
            ],
            'https' => [
                'timeout' => 15,
                'follow_location' => 1,
                'max_redirects' => 5,
                'header' => "User-Agent: Photobooth-RemoteFrame/1.0\r\n",
            ],
        ]);

        $contents = @file_get_contents($remoteUrl, false, $context);
        if ($contents === false || $contents === '') {
            LoggerService::getInstance()->getLogger('remoteframe')->error('Failed to download remote frame', [
                'url' => $remoteUrl,
                'key' => $cacheKey,
            ]);
            return file_exists($cachePath) ? $cachePath : null;
        }

        if (@file_put_contents($cachePath, $contents) === false) {
            LoggerService::getInstance()->getLogger('remoteframe')->error('Failed to write remote frame cache', [
                'path' => $cachePath,
            ]);
            return null;
        }

        @file_put_contents($metaPath, json_encode([
            'url' => $remoteUrl,
            'time' => time(),
        ]));

        return $cachePath;
    }

    protected static function isCacheFresh(string $cachePath, string $metaPath, string $remoteUrl): bool
    {
        if (!file_exists($cachePath) || !file_exists($metaPath)) {
            return false;
        }

        $meta = @json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta) || !isset($meta['time'], $meta['url'])) {
            return false;
        }

        if ($meta['url'] !== $remoteUrl) {
            return false;
        }

        return (time() - (int) $meta['time']) < self::CACHE_TTL;
    }

    protected static function cacheDir(): ?string
    {
        $dir = FolderEnum::PRIVATE->absolute() . DIRECTORY_SEPARATOR . self::CACHE_SUBDIR;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        return $dir;
    }

    protected static function sanitizeKey(string $key): string
    {
        $key = preg_replace('/[^a-z0-9_-]/i', '_', $key) ?? '';
        return $key === '' ? 'frame' : $key;
    }

    protected static function normalizeOneDriveUrl(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isOneDriveHost =
            $host === '1drv.ms' ||
            str_ends_with($host, 'onedrive.live.com') ||
            str_ends_with($host, 'sharepoint.com');

        if (!$isOneDriveHost) {
            return $url;
        }

        if (preg_match('/[?&]download=1\b/', $url)) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'download=1';
    }

    protected static function extensionFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path)) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                return $ext === 'jpeg' ? 'jpg' : $ext;
            }
        }
        return 'png';
    }
}
