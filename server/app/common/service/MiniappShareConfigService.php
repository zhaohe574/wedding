<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\storage\Driver as StorageDriver;

/**
 * 小程序分享图片配置与服务端渲染
 *
 * 每个页面独立保存在 la_config（type=miniapp_share，name=页面标识），
 * 源图 + 归一化参数（缩放/位移/底色）为真源，成品图由服务端按固定画幅渲染：
 *  - app_message（发送给好友）750×600（5:4）
 *  - timeline（分享到朋友圈）480×480（1:1）
 */
class MiniappShareConfigService
{
    public const CONFIG_TYPE = 'miniapp_share';
    public const STORAGE_DIR = 'uploads/share-images';
    public const APP_MESSAGE_WIDTH = 750;
    public const APP_MESSAGE_HEIGHT = 600;
    public const TIMELINE_WIDTH = 480;
    public const TIMELINE_HEIGHT = 480;

    public const CHANNEL_APP_MESSAGE = 'app_message';
    public const CHANNEL_TIMELINE = 'timeline';

    public const PRIORITY_OVERRIDE = 'override';
    public const PRIORITY_FALLBACK = 'fallback';

    public const PAGE_DEFINITIONS = [
        'default' => [
            'key' => 'default',
            'label' => '全站默认兜底',
            'path' => '*',
            'group' => 'global',
            'supports_priority' => false,
            'default_priority' => 'fallback',
            'description' => '未单独配置或页面内容无图时优先使用',
        ],
        'index' => [
            'key' => 'index',
            'label' => '首页',
            'path' => '/pages/index/index',
            'group' => 'main',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '小程序首页',
        ],
        'feed' => [
            'key' => 'feed',
            'label' => '动态广场',
            'path' => '/pages/feed/feed',
            'group' => 'main',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '动态列表页',
        ],
        'query' => [
            'key' => 'query',
            'label' => '查档期',
            'path' => '/pages/query/query',
            'group' => 'main',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '档期查询页',
        ],
        'search' => [
            'key' => 'search',
            'label' => '搜索页',
            'path' => '/pages/search/search',
            'group' => 'main',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '全站搜索页',
        ],
        'about' => [
            'key' => 'about',
            'label' => '关于我们',
            'path' => '/pages/about/about',
            'group' => 'main',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '品牌介绍页',
        ],
        'customer_service' => [
            'key' => 'customer_service',
            'label' => '客服管家',
            'path' => '/pages/customer-service/customer-service',
            'group' => 'main',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '顾问与客服联系页',
        ],
        'staff_list' => [
            'key' => 'staff_list',
            'label' => '服务人员列表',
            'path' => '/packages/pkg-catalog/pages/staff-list/staff-list',
            'group' => 'catalog',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '主持人/服务人员列表',
        ],
        'case_list' => [
            'key' => 'case_list',
            'label' => '案例列表',
            'path' => '/packages/pkg-catalog/pages/case-list/case-list',
            'group' => 'catalog',
            'supports_priority' => false,
            'default_priority' => 'override',
            'description' => '精选案例列表',
        ],
        'staff_detail' => [
            'key' => 'staff_detail',
            'label' => '服务人员详情',
            'path' => '/packages/pkg-catalog/pages/staff-detail/staff-detail',
            'group' => 'detail',
            'supports_priority' => true,
            'default_priority' => 'fallback',
            'description' => '服务人员个人详情页',
        ],
        'work_detail' => [
            'key' => 'work_detail',
            'label' => '作品详情',
            'path' => '/packages/pkg-catalog/pages/work-detail/work-detail',
            'group' => 'detail',
            'supports_priority' => true,
            'default_priority' => 'fallback',
            'description' => '作品集详情页',
        ],
        'article_detail' => [
            'key' => 'article_detail',
            'label' => '资讯详情',
            'path' => '/packages/pkg-catalog/pages/article-detail/article-detail',
            'group' => 'detail',
            'supports_priority' => true,
            'default_priority' => 'fallback',
            'description' => '文章资讯详情页',
        ],
        'feed_detail' => [
            'key' => 'feed_detail',
            'label' => '动态详情',
            'path' => '/packages/pkg-catalog/pages/feed-detail/feed-detail',
            'group' => 'detail',
            'supports_priority' => true,
            'default_priority' => 'fallback',
            'description' => '单条动态详情页',
        ],
        'card_poster' => [
            'key' => 'card_poster',
            'label' => '电子名片转发',
            'path' => '/packages/pkg-staff/pages/card-poster/card-poster',
            'group' => 'detail',
            'supports_priority' => true,
            'default_priority' => 'fallback',
            'description' => '人员工作台电子名片转发',
        ],
    ];

    /**
     * @notes 归一化绘制几何（与后台编辑器严格一致）
     * @param int $imgW 源图宽
     * @param int $imgH 源图高
     * @param int $frameW 画布宽
     * @param int $frameH 画布高
     * @param float $scale 用户缩放
     * @param float $offsetX 横向位移百分比
     * @param float $offsetY 纵向位移百分比
     * @return array
     */
    public static function computeDrawGeometry(
        int $imgW,
        int $imgH,
        int $frameW,
        int $frameH,
        float $scale,
        float $offsetX,
        float $offsetY
    ): array {
        $scale = min(3.0, max(0.5, $scale));
        $offsetX = min(100.0, max(-100.0, $offsetX));
        $offsetY = min(100.0, max(-100.0, $offsetY));

        $baseScale = max($frameW / $imgW, $frameH / $imgH);
        $drawW = max(1, (int) round($imgW * $baseScale * $scale));
        $drawH = max(1, (int) round($imgH * $baseScale * $scale));
        $left = (int) round(($frameW - $drawW) / 2 + ($offsetX / 100.0) * $frameW);
        $top = (int) round(($frameH - $drawH) / 2 + ($offsetY / 100.0) * $frameH);

        return [
            'draw_w' => $drawW,
            'draw_h' => $drawH,
            'left' => $left,
            'top' => $top,
            'scale' => $scale,
            'offset_x' => $offsetX,
            'offset_y' => $offsetY,
        ];
    }

    /**
     * @notes 后台读取全部页面配置
     * @return array
     */
    public static function getAdminConfig(): array
    {
        $pages = [];
        foreach (self::PAGE_DEFINITIONS as $pageKey => $definition) {
            $pages[] = self::formatAdminPage($definition, self::getStoredRecord($pageKey));
        }

        return ['pages' => $pages];
    }

    /**
     * @notes 保存单个页面配置（含服务端渲染）
     * @param string $pageKey
     * @param array $payload
     * @return array
     */
    public static function savePageConfig(string $pageKey, array $payload): array
    {
        if (!isset(self::PAGE_DEFINITIONS[$pageKey])) {
            throw new \InvalidArgumentException('不支持的页面标识');
        }

        $definition = self::PAGE_DEFINITIONS[$pageKey];
        $existing = self::getStoredRecord($pageKey);

        $enabled = array_key_exists('enabled', $payload)
            ? ((int)$payload['enabled'] === 1 ? 1 : 0)
            : (int)$existing['enabled'];

        if (empty($definition['supports_priority'])) {
            $priority = (string)$definition['default_priority'];
        } else {
            $priority = (string)($payload['priority'] ?? $existing['priority']);
            if (!in_array($priority, [self::PRIORITY_OVERRIDE, self::PRIORITY_FALLBACK], true)) {
                $priority = (string)$definition['default_priority'];
            }
        }

        $appMessage = self::normalizeChannelPayload(
            self::CHANNEL_APP_MESSAGE,
            $payload[self::CHANNEL_APP_MESSAGE] ?? null,
            $existing[self::CHANNEL_APP_MESSAGE]
        );
        $timeline = self::normalizeChannelPayload(
            self::CHANNEL_TIMELINE,
            $payload[self::CHANNEL_TIMELINE] ?? null,
            $existing[self::CHANNEL_TIMELINE]
        );

        $appMessage = self::applyRendering($pageKey, self::CHANNEL_APP_MESSAGE, $appMessage, $appMessage['source_image'], $existing);
        $timelineSource = $timeline['use_same_source'] === 1 ? $appMessage['source_image'] : $timeline['source_image'];
        $timeline = self::applyRendering($pageKey, self::CHANNEL_TIMELINE, $timeline, $timelineSource, $existing);

        $record = [
            'enabled' => $enabled,
            'priority' => $priority,
            self::CHANNEL_APP_MESSAGE => array_merge($appMessage, [
                'source_image' => $appMessage['source_image'],
                'rendered_image' => $appMessage['rendered_image'],
                'signature' => $appMessage['signature'],
            ]),
            self::CHANNEL_TIMELINE => array_merge($timeline, [
                'use_same_source' => $timeline['use_same_source'],
                'source_image' => $timeline['source_image'],
                'rendered_image' => $timeline['rendered_image'],
                'signature' => $timeline['signature'],
            ]),
            'updated_at' => time(),
        ];

        $record[self::CHANNEL_APP_MESSAGE] = self::orderChannel(self::CHANNEL_APP_MESSAGE, $record[self::CHANNEL_APP_MESSAGE]);
        $record[self::CHANNEL_TIMELINE] = self::orderChannel(self::CHANNEL_TIMELINE, $record[self::CHANNEL_TIMELINE]);

        ConfigService::set(self::CONFIG_TYPE, $pageKey, $record);

        return self::formatAdminPage($definition, $record);
    }

    /**
     * @notes 保存配置（兼容单页与批量）
     * @param array $params
     * @return array
     */
    public static function saveConfig(array $params): array
    {
        if (array_key_exists('page_key', $params) || array_key_exists('key', $params)) {
            $pageKey = (string)($params['page_key'] ?? $params['key'] ?? '');
            self::savePageConfig($pageKey, $params);

            return self::getAdminConfig();
        }

        if (isset($params['pages']) && is_array($params['pages'])) {
            foreach ($params['pages'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $pageKey = (string)($item['key'] ?? $item['page_key'] ?? '');
                if ($pageKey === '') {
                    continue;
                }
                self::savePageConfig($pageKey, $item);
            }
        }

        return self::getAdminConfig();
    }

    /**
     * @notes 小程序端公开配置（仅启用且已有成品图的页面）
     * @return array
     */
    public static function getPublicConfig(): array
    {
        $result = [];
        foreach (self::PAGE_DEFINITIONS as $pageKey => $definition) {
            $record = self::getStoredRecord($pageKey);
            if ($record['enabled'] !== 1) {
                continue;
            }

            $appRendered = (string)$record[self::CHANNEL_APP_MESSAGE]['rendered_image'];
            $tlRendered = (string)$record[self::CHANNEL_TIMELINE]['rendered_image'];
            if ($appRendered === '' && $tlRendered === '') {
                continue;
            }

            $result[$pageKey] = [
                'priority' => (string)$record['priority'],
                'app_message' => $appRendered !== '' ? FileService::getFileUrl($appRendered) : '',
                'timeline' => $tlRendered !== '' ? FileService::getFileUrl($tlRendered) : '',
            ];
        }

        return $result;
    }

    /**
     * @notes 渲染带留白的成品图（优先 Imagick，异常自动回退 GD）
     * @param string $sourceRef 源图（本地相对路径 / 本地绝对路径 / http(s) URL）
     * @param int $frameW
     * @param int $frameH
     * @param float $scale
     * @param float $offsetX
     * @param float $offsetY
     * @param string $bgColor
     * @param string $targetPath
     * @return bool
     */
    public static function renderFramedJpeg(
        string $sourceRef,
        int $frameW,
        int $frameH,
        float $scale,
        float $offsetX,
        float $offsetY,
        string $bgColor,
        string $targetPath
    ): bool {
        if (class_exists('\Imagick')) {
            $resolved = self::resolveSource($sourceRef);
            try {
                self::renderByImagick($resolved['path'], $frameW, $frameH, $scale, $offsetX, $offsetY, $bgColor, $targetPath);

                return true;
            } catch (\Throwable $e) {
                if (is_file($targetPath)) {
                    @unlink($targetPath);
                }
            } finally {
                if ($resolved['temporary'] && is_file($resolved['path'])) {
                    @unlink($resolved['path']);
                }
            }
        }

        return self::renderFramedJpegByGd($sourceRef, $frameW, $frameH, $scale, $offsetX, $offsetY, $bgColor, $targetPath);
    }

    /**
     * @notes GD 渲染（单测可直接覆盖）
     * @param string $sourceRef
     * @param int $frameW
     * @param int $frameH
     * @param float $scale
     * @param float $offsetX
     * @param float $offsetY
     * @param string $bgColor
     * @param string $targetPath
     * @return bool
     */
    public static function renderFramedJpegByGd(
        string $sourceRef,
        int $frameW,
        int $frameH,
        float $scale,
        float $offsetX,
        float $offsetY,
        string $bgColor,
        string $targetPath
    ): bool {
        $resolved = self::resolveSource($sourceRef);
        try {
            $src = self::createGdImage($resolved['path']);
            $imgW = imagesx($src);
            $imgH = imagesy($src);

            $geometry = self::computeDrawGeometry($imgW, $imgH, $frameW, $frameH, $scale, $offsetX, $offsetY);

            $canvas = imagecreatetruecolor($frameW, $frameH);
            if ($canvas === false) {
                imagedestroy($src);
                throw new \RuntimeException('画布创建失败');
            }

            $rgb = self::hexToRgb($bgColor);
            imagefill($canvas, 0, 0, (int)imagecolorallocate($canvas, $rgb[0], $rgb[1], $rgb[2]));
            imagealphablending($canvas, true);
            imagecopyresampled(
                $canvas,
                $src,
                $geometry['left'],
                $geometry['top'],
                0,
                0,
                $geometry['draw_w'],
                $geometry['draw_h'],
                $imgW,
                $imgH
            );

            $written = imagejpeg($canvas, $targetPath, 88);
            imagedestroy($canvas);
            imagedestroy($src);

            if (!$written) {
                throw new \RuntimeException('成品图写入失败');
            }

            return true;
        } finally {
            if ($resolved['temporary'] && is_file($resolved['path'])) {
                @unlink($resolved['path']);
            }
        }
    }

    // ------------------------------------------------------------------ 渲染实现

    /**
     * @notes Imagick 渲染
     */
    private static function renderByImagick(
        string $path,
        int $frameW,
        int $frameH,
        float $scale,
        float $offsetX,
        float $offsetY,
        string $bgColor,
        string $targetPath
    ): void {
        $image = new \Imagick($path);
        if ($image->getNumberImages() > 1) {
            $image->setIteratorIndex(0);
            $firstFrame = $image->getImage();
            $image->clear();
            $image = $firstFrame;
        }
        $image->autoOrient();

        $geometry = self::computeDrawGeometry(
            $image->getImageWidth(),
            $image->getImageHeight(),
            $frameW,
            $frameH,
            $scale,
            $offsetX,
            $offsetY
        );

        $canvas = new \Imagick();
        $canvas->newImage($frameW, $frameH, new \ImagickPixel($bgColor), 'jpeg');

        $image->resizeImage($geometry['draw_w'], $geometry['draw_h'], \Imagick::FILTER_LANCZOS, 1);
        $image->setImagePage(0, 0, 0, 0);
        $canvas->compositeImage($image, \Imagick::COMPOSITE_OVER, $geometry['left'], $geometry['top']);

        $canvas->setImageFormat('jpeg');
        $canvas->setImageCompression(\Imagick::COMPRESSION_JPEG);
        $canvas->setImageCompressionQuality(88);
        $canvas->stripImage();
        $canvas->writeImage($targetPath);

        $canvas->clear();
        $image->clear();
    }

    /**
     * @notes 读取 GD 图像（JPEG 支持 EXIF 方向校正）
     * @return \GdImage|resource
     */
    private static function createGdImage(string $path)
    {
        $info = @getimagesize($path);
        if ($info === false) {
            throw new \RuntimeException('源图不可识别');
        }

        $type = (int)($info[2] ?? 0);
        $image = null;
        switch ($type) {
            case IMAGETYPE_JPEG:
                $image = @imagecreatefromjpeg($path);
                break;
            case IMAGETYPE_PNG:
                $image = @imagecreatefrompng($path);
                break;
            case IMAGETYPE_WEBP:
                $image = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null;
                break;
            default:
                $image = null;
        }

        if ($image === false || $image === null) {
            throw new \RuntimeException('源图读取失败');
        }

        if ($type === IMAGETYPE_JPEG) {
            $image = self::applyExifOrientation($image, $path);
        }

        return $image;
    }

    /**
     * @notes EXIF 方向校正
     * @param mixed $image
     * @return mixed
     */
    private static function applyExifOrientation($image, string $path)
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = (int)($exif['Orientation'] ?? 1);
        $angle = 0;
        switch ($orientation) {
            case 3:
                $angle = 180;
                break;
            case 6:
                $angle = -90;
                break;
            case 8:
                $angle = 90;
                break;
        }

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }

    // ------------------------------------------------------------------ 源图定位

    /**
     * @notes 定位可读取的源图文件
     * @param string $sourceRef
     * @return array{path:string, temporary:bool}
     */
    private static function resolveSource(string $sourceRef): array
    {
        $sourceRef = trim($sourceRef);
        if ($sourceRef === '') {
            throw new \RuntimeException('缺少源图');
        }

        $publicRoot = realpath(public_path());
        $tempRoot = realpath(sys_get_temp_dir());

        if (!preg_match('#^https?://#i', $sourceRef)) {
            $candidate = public_path() . ltrim($sourceRef, '/');
            $realCandidate = realpath($candidate);
            if (
                $realCandidate !== false
                && $publicRoot !== false
                && strpos($realCandidate, $publicRoot . DIRECTORY_SEPARATOR) === 0
                && is_file($realCandidate)
            ) {
                return ['path' => $realCandidate, 'temporary' => false];
            }

            $realDirect = realpath($sourceRef);
            if (
                $realDirect !== false
                && is_file($realDirect)
                && (
                    ($publicRoot !== false && strpos($realDirect, $publicRoot . DIRECTORY_SEPARATOR) === 0)
                    || ($tempRoot !== false && strpos($realDirect, $tempRoot . DIRECTORY_SEPARATOR) === 0)
                )
            ) {
                return ['path' => $realDirect, 'temporary' => false];
            }

            // 云存储（OSS / COS / 七牛）下的相对路径不在本地磁盘，还原完整 URL 后拉取
            $remoteUrl = FileService::getFileUrl($sourceRef);
            if ($remoteUrl !== '' && preg_match('#^https?://#i', $remoteUrl)) {
                return ['path' => self::downloadSource($remoteUrl), 'temporary' => true];
            }

            throw new \RuntimeException('源图不存在');
        }

        $relative = (string)FileService::setFileUrl($sourceRef);
        if ($relative !== '' && !preg_match('#^https?://#i', $relative)) {
            $realLocal = realpath(public_path() . ltrim($relative, '/'));
            if (
                $realLocal !== false
                && $publicRoot !== false
                && strpos($realLocal, $publicRoot . DIRECTORY_SEPARATOR) === 0
                && is_file($realLocal)
            ) {
                return ['path' => $realLocal, 'temporary' => false];
            }
        }

        return ['path' => self::downloadSource($sourceRef), 'temporary' => true];
    }

    /**
     * @notes 下载远程源图到系统临时文件
     */
    private static function downloadSource(string $url): string
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('不支持的源图协议');
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'share-src-');
        if ($tempPath === false) {
            throw new \RuntimeException('临时文件创建失败');
        }

        $handle = @fopen($tempPath, 'wb');
        if ($handle === false) {
            @unlink($tempPath);
            throw new \RuntimeException('临时文件不可写');
        }

        try {
            $curl = curl_init($url);
            if ($curl === false) {
                throw new \RuntimeException('源图下载失败');
            }
            curl_setopt($curl, CURLOPT_FILE, $handle);
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($curl, CURLOPT_TIMEOUT, 8);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 8);
            curl_setopt($curl, CURLOPT_MAXFILESIZE, 15 * 1024 * 1024);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
            $ok = curl_exec($curl);
            curl_close($curl);

            if ($ok === false) {
                throw new \RuntimeException('源图下载失败');
            }
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($tempPath);
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException('源图下载失败', 0, $e);
        }

        fclose($handle);
        clearstatcache(true, $tempPath);

        if (!is_file($tempPath) || (int)filesize($tempPath) <= 0 || (int)filesize($tempPath) > 15 * 1024 * 1024) {
            @unlink($tempPath);
            throw new \RuntimeException('源图下载失败');
        }

        if (@getimagesize($tempPath) === false) {
            @unlink($tempPath);
            throw new \RuntimeException('源图格式不支持');
        }

        return $tempPath;
    }

    // ------------------------------------------------------------------ 配置归一化

    /**
     * @notes 读取并归一化已保存记录
     */
    private static function getStoredRecord(string $pageKey): array
    {
        $definition = self::PAGE_DEFINITIONS[$pageKey];
        $stored = ConfigService::get(self::CONFIG_TYPE, $pageKey, []);

        return self::normalizeRecord($definition, is_array($stored) ? $stored : []);
    }

    private static function normalizeRecord(array $definition, array $stored): array
    {
        $priority = (string)($stored['priority'] ?? $definition['default_priority']);
        if (empty($definition['supports_priority'])) {
            $priority = (string)$definition['default_priority'];
        } elseif (!in_array($priority, [self::PRIORITY_OVERRIDE, self::PRIORITY_FALLBACK], true)) {
            $priority = (string)$definition['default_priority'];
        }

        return [
            'enabled' => (int)($stored['enabled'] ?? 0) === 1 ? 1 : 0,
            'priority' => $priority,
            self::CHANNEL_APP_MESSAGE => self::normalizeChannelRecord(
                self::CHANNEL_APP_MESSAGE,
                is_array($stored[self::CHANNEL_APP_MESSAGE] ?? null) ? $stored[self::CHANNEL_APP_MESSAGE] : []
            ),
            self::CHANNEL_TIMELINE => self::normalizeChannelRecord(
                self::CHANNEL_TIMELINE,
                is_array($stored[self::CHANNEL_TIMELINE] ?? null) ? $stored[self::CHANNEL_TIMELINE] : []
            ),
            'updated_at' => (int)($stored['updated_at'] ?? 0),
        ];
    }

    private static function normalizeChannelRecord(string $channel, array $stored): array
    {
        $record = [
            'source_image' => trim((string)($stored['source_image'] ?? '')),
            'rendered_image' => trim((string)($stored['rendered_image'] ?? '')),
            'signature' => (string)($stored['signature'] ?? ''),
            'offset_x' => self::clampOffset((float)($stored['offset_x'] ?? 0.0)),
            'offset_y' => self::clampOffset((float)($stored['offset_y'] ?? 0.0)),
            'scale' => self::clampScale((float)($stored['scale'] ?? 1.0)),
            'bg_color' => self::normalizeBgColor((string)($stored['bg_color'] ?? '#FFFFFF')),
        ];

        if ($channel === self::CHANNEL_TIMELINE) {
            $record['use_same_source'] = (int)($stored['use_same_source'] ?? 1) === 0 ? 0 : 1;
        }

        return self::orderChannel($channel, $record);
    }

    /**
     * @notes 合并入参（局部更新不覆盖未传字段）
     */
    private static function normalizeChannelPayload(string $channel, $payload, array $existing): array
    {
        $payload = is_array($payload) ? $payload : [];
        $record = $existing;

        if (array_key_exists('source_image', $payload)) {
            $record['source_image'] = self::normalizeStoredUri((string)$payload['source_image']);
        }
        if (array_key_exists('offset_x', $payload)) {
            $record['offset_x'] = self::clampOffset((float)$payload['offset_x']);
        }
        if (array_key_exists('offset_y', $payload)) {
            $record['offset_y'] = self::clampOffset((float)$payload['offset_y']);
        }
        if (array_key_exists('scale', $payload)) {
            $record['scale'] = self::clampScale((float)$payload['scale']);
        }
        if (array_key_exists('bg_color', $payload)) {
            $record['bg_color'] = self::normalizeBgColor((string)$payload['bg_color']);
        }
        if ($channel === self::CHANNEL_TIMELINE) {
            if (array_key_exists('use_same_source', $payload)) {
                $record['use_same_source'] = (int)$payload['use_same_source'] === 0 ? 0 : 1;
            }
            if (!array_key_exists('use_same_source', $record)) {
                $record['use_same_source'] = 1;
            }
        }

        // 渲染产物与签名由渲染流程重新计算
        $record['rendered_image'] = (string)($existing['rendered_image'] ?? '');
        $record['signature'] = (string)($existing['signature'] ?? '');

        return self::orderChannel($channel, $record);
    }

    /**
     * @notes 按渠道生成成品图与签名
     */
    private static function applyRendering(
        string $pageKey,
        string $channel,
        array $channelConfig,
        string $effectiveSource,
        array $existing
    ): array {
        [$frameW, $frameH] = self::frameSize($channel);

        $signature = md5((string)json_encode([
            $effectiveSource,
            round((float)$channelConfig['offset_x'], 2),
            round((float)$channelConfig['offset_y'], 2),
            round((float)$channelConfig['scale'], 4),
            (string)$channelConfig['bg_color'],
            $frameW,
            $frameH,
        ]));

        if ($effectiveSource === '') {
            $channelConfig['rendered_image'] = '';
            $channelConfig['signature'] = '';

            return $channelConfig;
        }

        $existingRendered = (string)($existing[$channel]['rendered_image'] ?? '');
        $existingSignature = (string)($existing[$channel]['signature'] ?? '');

        if (
            $signature === $existingSignature
            && $existingRendered !== ''
            && self::renderedFileExists($existingRendered)
        ) {
            $channelConfig['rendered_image'] = $existingRendered;
            $channelConfig['signature'] = $signature;

            return $channelConfig;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'share-render-');
        if ($tempPath === false) {
            throw new \RuntimeException('临时文件创建失败');
        }
        $tempJpg = $tempPath . '.jpg';

        try {
            self::renderFramedJpeg(
                $effectiveSource,
                $frameW,
                $frameH,
                (float)$channelConfig['scale'],
                (float)$channelConfig['offset_x'],
                (float)$channelConfig['offset_y'],
                (string)$channelConfig['bg_color'],
                $tempJpg
            );

            if (!is_file($tempJpg) || (int)filesize($tempJpg) <= 0) {
                throw new \RuntimeException('分享图渲染失败');
            }

            $channelConfig['rendered_image'] = self::persistRenderedFile($tempJpg, $pageKey, $channel, $signature);
            $channelConfig['signature'] = $signature;
        } finally {
            if (is_file($tempJpg)) {
                @unlink($tempJpg);
            }
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }

        return $channelConfig;
    }

    /**
     * @notes 成品图落盘/上传到当前默认存储
     */
    private static function persistRenderedFile(string $tempPath, string $pageKey, string $channel, string $signature): string
    {
        $folder = self::STORAGE_DIR . '/' . date('Ym');
        $fileName = sprintf(
            'share_%s_%s_%s.jpg',
            preg_replace('/[^a-z0-9_]/i', '', $pageKey),
            preg_replace('/[^a-z0-9_]/i', '', $channel),
            substr(preg_replace('/[^a-z0-9]/i', '', $signature), 0, 12)
        );

        if (self::getStorageDefault() !== 'local') {
            $storageConfig = ConfigService::get('storage') ?? ['local' => []];
            if (empty($storageConfig[self::getStorageDefault()]) || !is_array($storageConfig[self::getStorageDefault()])) {
                throw new \RuntimeException('云存储配置缺失');
            }

            $driver = new StorageDriver([
                'default' => self::getStorageDefault(),
                'engine' => $storageConfig,
            ]);
            $driver->setUploadFileByReal($tempPath, $fileName);
            $uploadedFileName = str_replace('\\', '/', (string)$driver->getFileName());
            if (!$driver->upload($folder)) {
                throw new \RuntimeException('分享图上传失败');
            }

            return $folder . '/' . $uploadedFileName;
        }

        $relativePath = $folder . '/' . $fileName;
        $absolutePath = public_path() . ltrim($relativePath, '/');
        $directory = dirname($absolutePath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('分享图目录创建失败');
        }

        if (!@rename($tempPath, $absolutePath)) {
            if (!@copy($tempPath, $absolutePath)) {
                throw new \RuntimeException('分享图保存失败');
            }
            @unlink($tempPath);
        }

        clearstatcache(true, $absolutePath);
        if (!is_file($absolutePath) || (int)filesize($absolutePath) <= 0) {
            @unlink($absolutePath);
            throw new \RuntimeException('分享图保存失败');
        }

        return $relativePath;
    }

    // ------------------------------------------------------------------ 视图与工具

    private static function formatAdminPage(array $definition, array $record): array
    {
        $appMessage = $record[self::CHANNEL_APP_MESSAGE];
        $appMessage['source_image'] = $appMessage['source_image'] !== ''
            ? FileService::getFileUrl((string)$appMessage['source_image'])
            : '';
        $appMessage['rendered_image'] = $appMessage['rendered_image'] !== ''
            ? FileService::getFileUrl((string)$appMessage['rendered_image'])
            : '';

        $timeline = $record[self::CHANNEL_TIMELINE];
        $timeline['source_image'] = $timeline['source_image'] !== ''
            ? FileService::getFileUrl((string)$timeline['source_image'])
            : '';
        $timeline['rendered_image'] = $timeline['rendered_image'] !== ''
            ? FileService::getFileUrl((string)$timeline['rendered_image'])
            : '';

        return array_merge($definition, [
            'enabled' => $record['enabled'],
            'priority' => $record['priority'],
            self::CHANNEL_APP_MESSAGE => $appMessage,
            self::CHANNEL_TIMELINE => $timeline,
            'updated_at' => $record['updated_at'],
        ]);
    }

    /**
     * @notes 转为存储相对路径（同域 URL 还原；外部 URL 保留）
     */
    private static function normalizeStoredUri(string $uri): string
    {
        $uri = trim($uri);
        if ($uri === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $uri)) {
            $relative = (string)FileService::setFileUrl($uri);
            if ($relative !== $uri && !preg_match('#^https?://#i', $relative)) {
                return ltrim($relative, '/');
            }

            return $uri;
        }

        return ltrim($uri, '/');
    }

    private static function normalizeBgColor(string $color): string
    {
        $color = trim($color);
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            return '#FFFFFF';
        }

        return strtoupper($color);
    }

    private static function clampOffset(float $value): float
    {
        return min(100.0, max(-100.0, $value));
    }

    private static function clampScale(float $value): float
    {
        return min(3.0, max(0.5, $value));
    }

    /**
     * @return array{0:int,1:int}
     */
    private static function frameSize(string $channel): array
    {
        if ($channel === self::CHANNEL_TIMELINE) {
            return [self::TIMELINE_WIDTH, self::TIMELINE_HEIGHT];
        }

        return [self::APP_MESSAGE_WIDTH, self::APP_MESSAGE_HEIGHT];
    }

    /**
     * @notes 固定字段顺序，便于后台与前端稳定读取
     */
    private static function orderChannel(string $channel, array $record): array
    {
        $ordered = [];
        if ($channel === self::CHANNEL_TIMELINE) {
            $ordered['use_same_source'] = (int)($record['use_same_source'] ?? 1) === 0 ? 0 : 1;
        }
        $ordered['source_image'] = (string)($record['source_image'] ?? '');
        $ordered['rendered_image'] = (string)($record['rendered_image'] ?? '');
        $ordered['signature'] = (string)($record['signature'] ?? '');
        $ordered['offset_x'] = (float)($record['offset_x'] ?? 0.0);
        $ordered['offset_y'] = (float)($record['offset_y'] ?? 0.0);
        $ordered['scale'] = (float)($record['scale'] ?? 1.0);
        $ordered['bg_color'] = (string)($record['bg_color'] ?? '#FFFFFF');

        return $ordered;
    }

    private static function renderedFileExists(string $rendered): bool
    {
        if ($rendered === '') {
            return false;
        }

        if (self::getStorageDefault() !== 'local') {
            return true;
        }

        if (preg_match('#^https?://#i', $rendered)) {
            return true;
        }

        return is_file(public_path() . ltrim($rendered, '/'));
    }

    private static function getStorageDefault(): string
    {
        return (string)ConfigService::get('storage', 'default', 'local');
    }

    /**
     * @return array{0:int,1:int,2:int}
     */
    private static function hexToRgb(string $color): array
    {
        $color = self::normalizeBgColor($color);

        return [
            (int)hexdec(substr($color, 1, 2)),
            (int)hexdec(substr($color, 3, 2)),
            (int)hexdec(substr($color, 5, 2)),
        ];
    }
}
