<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务人员专属小程序码服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\service\storage\Driver as StorageDriver;
use app\common\service\wechat\WeChatConfigService;
use app\common\service\wechat\WeChatMnpService;
use think\facade\Cache;
use think\facade\Log;

/**
 * 服务人员个人主页专属小程序码
 * Class StaffMiniappCodeService
 * @package app\common\service
 */
class StaffMiniappCodeService
{
    public const STAFF_DETAIL_PAGE = 'packages/pkg-catalog/pages/staff-detail/staff-detail';
    public const STORAGE_DIR = 'uploads/miniapp-code/staff';
    public const CACHE_KEY_PREFIX = 'staff_mnp_code_v1:';
    public const SOURCE_STAFF_MNP = 'staff_mnp';
    public const SOURCE_GLOBAL_FALLBACK = 'global_fallback';
    public const SOURCE_NONE = 'none';

    private const ALLOWED_ENV_VERSIONS = ['release', 'trial', 'develop'];
    private const MIN_VALID_FILE_BYTES = 256;
    private const CACHE_TTL = 86400 * 30;

    /** @var callable|null 可注入生成器，签名 fn(string $scene, string $page, array $options): string */
    private static $codeGenerator = null;

    public static function setCodeGenerator(?callable $generator): void
    {
        self::$codeGenerator = $generator;
    }

    public static function buildScene(int $staffId): string
    {
        return 'id=' . $staffId . '&s=1';
    }

    public static function resolveEnvVersion(?string $override = null): string
    {
        $candidates = [
            $override,
            env('wechat.mnp_code_env_version', ''),
            getenv('WECHAT_MNP_CODE_ENV_VERSION'),
        ];

        $value = '';
        foreach ($candidates as $candidate) {
            $normalized = strtolower(trim((string)$candidate));
            if ($normalized !== '') {
                $value = $normalized;
                break;
            }
        }

        return in_array($value, self::ALLOWED_ENV_VERSIONS, true) ? $value : 'release';
    }

    /**
     * @notes 获取服务人员个人主页专属小程序码（本地/云存储缓存，失败降级全局统一码）
     */
    public static function getStaffDetailCode(int $staffId, bool $forceRefresh = false, ?string $envVersion = null): array
    {
        $resolvedEnv = self::resolveEnvVersion($envVersion);
        $scene = self::buildScene($staffId);
        if ($staffId <= 0) {
            return self::buildFallbackResult($resolvedEnv, '', '无效服务人员ID');
        }

        $hash = substr(md5(self::STAFF_DETAIL_PAGE . '|' . $scene . '|' . $resolvedEnv), 0, 12);
        $fileName = 'staff_' . $staffId . '_' . $resolvedEnv . '_' . $hash . '.png';
        $relativePath = self::STORAGE_DIR . '/' . $fileName;
        $cacheKey = self::CACHE_KEY_PREFIX . $staffId . ':' . $resolvedEnv . ':' . $hash;

        try {
            $storageDefault = (string)(ConfigService::get('storage', 'default', 'local') ?: 'local');

            if (!$forceRefresh) {
                if ($storageDefault === 'local') {
                    $absolutePath = public_path() . ltrim($relativePath, '/');
                    clearstatcache(true, $absolutePath);
                    if (is_file($absolutePath) && (int)filesize($absolutePath) > self::MIN_VALID_FILE_BYTES) {
                        return self::buildSuccessResult($relativePath, $resolvedEnv, $scene);
                    }
                } else {
                    $cachedPath = Cache::get($cacheKey);
                    if (is_string($cachedPath) && trim($cachedPath) !== '') {
                        return self::buildSuccessResult(trim($cachedPath), $resolvedEnv, $scene);
                    }
                }
            }

            $options = [
                'env_version' => $resolvedEnv,
                'check_path' => false,
                'width' => 430,
                'is_hyaline' => false,
            ];

            if (self::$codeGenerator !== null) {
                $binary = (string)(self::$codeGenerator)($scene, self::STAFF_DETAIL_PAGE, $options);
            } else {
                $mnpConfig = WeChatConfigService::getMnpConfig();
                if (empty($mnpConfig['app_id']) || empty($mnpConfig['secret'])) {
                    return self::buildFallbackResult($resolvedEnv, $scene, '小程序配置缺失');
                }
                $binary = (new WeChatMnpService())->getUnlimitedWxaCode($scene, self::STAFF_DETAIL_PAGE, $options);
            }

            if ($binary === '') {
                throw new \RuntimeException('获取小程序码失败：响应为空');
            }

            if ($storageDefault === 'local') {
                $absolutePath = public_path() . ltrim($relativePath, '/');
                self::writeLocalFile($absolutePath, $binary);
                $storedRelativePath = $relativePath;
            } else {
                $storedRelativePath = self::persistCloudFile($binary, $fileName, $storageDefault);
            }

            Cache::set($cacheKey, $storedRelativePath, self::CACHE_TTL);

            return self::buildSuccessResult($storedRelativePath, $resolvedEnv, $scene);
        } catch (\Throwable $e) {
            Log::warning(sprintf(
                'staff miniapp code generate failed: staff_id=%d env_version=%s error=%s',
                $staffId,
                $resolvedEnv,
                $e->getMessage()
            ));
            return self::buildFallbackResult($resolvedEnv, $scene, $e->getMessage());
        }
    }

    private static function writeLocalFile(string $absolutePath, string $binary): void
    {
        $directory = dirname($absolutePath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('小程序码目录创建失败');
        }

        $tempPath = $absolutePath . '.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tempPath, $binary) === false) {
            @unlink($tempPath);
            throw new \RuntimeException('小程序码保存失败');
        }

        if (!@rename($tempPath, $absolutePath)) {
            if (!@copy($tempPath, $absolutePath)) {
                @unlink($tempPath);
                throw new \RuntimeException('小程序码保存失败');
            }
            @unlink($tempPath);
        }

        clearstatcache(true, $absolutePath);
        if (!is_file($absolutePath) || (int)filesize($absolutePath) <= self::MIN_VALID_FILE_BYTES) {
            throw new \RuntimeException('小程序码文件校验失败');
        }
    }

    private static function persistCloudFile(string $binary, string $fileName, string $storageDefault): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'staff_mnp_');
        if ($tempPath === false) {
            throw new \RuntimeException('小程序码临时文件创建失败');
        }

        try {
            if (@file_put_contents($tempPath, $binary) === false) {
                throw new \RuntimeException('小程序码临时文件写入失败');
            }
            if ((int)filesize($tempPath) <= self::MIN_VALID_FILE_BYTES) {
                throw new \RuntimeException('小程序码文件校验失败');
            }

            $storageConfig = ConfigService::get('storage') ?? ['local' => []];
            if (empty($storageConfig[$storageDefault]) || !is_array($storageConfig[$storageDefault])) {
                throw new \RuntimeException('云存储配置缺失');
            }

            $driver = new StorageDriver([
                'default' => $storageDefault,
                'engine' => $storageConfig,
            ]);
            $driver->setUploadFileByReal($tempPath, $fileName);
            $uploadedFileName = str_replace('\\', '/', (string)$driver->getFileName());
            if (!$driver->upload(self::STORAGE_DIR)) {
                throw new \RuntimeException('小程序码上传失败');
            }

            return self::STORAGE_DIR . '/' . $uploadedFileName;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private static function buildSuccessResult(string $relativePath, string $envVersion, string $scene): array
    {
        return [
            'relative_path' => $relativePath,
            'url' => FileService::getFileUrl($relativePath),
            'source' => self::SOURCE_STAFF_MNP,
            'env_version' => $envVersion,
            'scene' => $scene,
            'page' => self::STAFF_DETAIL_PAGE,
            'error' => '',
        ];
    }

    private static function buildFallbackResult(string $envVersion, string $scene, string $error): array
    {
        $global = StaffScheduleConfirmLetterService::getGlobalQrcodeConfig();
        $relativePath = trim((string)($global['schedule_qrcode_image'] ?? ''));
        $url = trim((string)($global['schedule_qrcode_image_url'] ?? ''));

        return [
            'relative_path' => $relativePath,
            'url' => $url,
            'source' => $relativePath !== '' ? self::SOURCE_GLOBAL_FALLBACK : self::SOURCE_NONE,
            'env_version' => $envVersion,
            'scene' => $scene,
            'page' => self::STAFF_DETAIL_PAGE,
            'error' => $error,
        ];
    }
}
