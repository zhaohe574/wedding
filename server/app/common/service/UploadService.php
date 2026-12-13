<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\common\service;


use app\common\enum\FileEnum;
use app\common\model\file\File;
use app\common\service\storage\Driver as StorageDriver;
use Exception;


class UploadService
{
    private const MAX_VIDEO_SIZE = 104857600; // 100MB
    private const MAX_FILE_SIZE = 52428800;   // 50MB
    private const MAX_AUDIO_SIZE = 52428800;  // 50MB

    /**
     * @notes 归一化音频波形峰值数组（0~100 整数，最多 256 点）
     * @param mixed $raw JSON 字符串或 PHP 数组
     * @return array
     */
    public static function normalizeWaveformPeaks($raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $numbers = [];
        foreach ($raw as $value) {
            if (is_numeric($value)) {
                $numbers[] = (float)$value;
            }
        }
        if (empty($numbers)) {
            return [];
        }

        $max = max($numbers);
        $isUnitScale = $max > 0 && $max <= 1.0;

        $peaks = [];
        foreach ($numbers as $number) {
            $scaled = $isUnitScale ? $number * 100 : $number;
            $peaks[] = max(0, min(100, (int)round($scaled)));
        }

        if (count($peaks) > 256) {
            $total = count($peaks);
            $sampled = [];
            for ($index = 0; $index < 256; $index++) {
                $sourceIndex = (int)floor($index * ($total - 1) / 255);
                $sampled[] = $peaks[$sourceIndex];
            }
            $peaks = $sampled;
        }

        return $peaks;
    }

    /**
     * @notes 归一化音频波形状态：'' / 'ready' / 'fallback'
     * @param mixed $status
     * @param array $peaks
     * @return string
     */
    public static function normalizeWaveformStatus($status, array $peaks): string
    {
        $status = strtolower(trim((string)$status));
        if (!in_array($status, ['', 'ready', 'fallback'], true)) {
            $status = '';
        }

        if (empty($peaks)) {
            return '';
        }

        return $status === '' ? 'ready' : $status;
    }

    /**
     * @notes 校验视频/文件上传体积上限
     */
    private static function guardFileSize(array $fileInfo, int $maxBytes, string $label): void
    {
        $size = (int)($fileInfo['size'] ?? 0);
        if ($size > $maxBytes) {
            $maxMb = (int)round($maxBytes / 1048576);
            throw new Exception("{$label}大小不能超过{$maxMb}MB，请压缩后重新上传");
        }
    }

    /**
     * @notes 上传图片
     * @param $cid
     * @param int $user_id
     * @param string $saveDir
     * @return array
     * @throws Exception
     * @author 段誉
     * @date 2021/12/29 16:30
     */
    public static function image($cid, int $sourceId = 0, int $source = FileEnum::SOURCE_ADMIN, string $saveDir = 'uploads/images')
    {
        $optimizedUploadPath = '';
        $shouldCleanupOptimizedFile = false;
        try {
            $config = [
                'default' => ConfigService::get('storage', 'default', 'local'),
                'engine'  => ConfigService::get('storage') ?? ['local'=>[]],
            ];

            // 2、执行文件上传
            $StorageDriver = new StorageDriver($config);
            $StorageDriver->setUploadFile('file');
            $originalFileInfo = $StorageDriver->getFileInfo();
            $fileInfo = $originalFileInfo;

            // 校验上传文件后缀
            if (!in_array(strtolower($fileInfo['ext']), config('project.file_image'))) {
                throw new Exception("上传图片不允许上传". $fileInfo['ext'] . "文件");
            }

            MobileImageService::guardUploadSize($fileInfo);
            $preparedUpload = MobileImageService::prepareUploadFile($fileInfo);
            $optimizedUploadPath = (string) ($preparedUpload['path'] ?? '');
            $shouldCleanupOptimizedFile = (bool) ($preparedUpload['cleanup'] ?? false);
            if ($shouldCleanupOptimizedFile && $optimizedUploadPath !== '') {
                $StorageDriver->setUploadFileByReal($optimizedUploadPath);
            }
            $fileName = $StorageDriver->getFileName();

            // 上传文件
            $saveDir = self::getUploadUrl($saveDir);
            if (!$StorageDriver->upload($saveDir)) {
                throw new Exception($StorageDriver->getError());
            }

            // 3、处理文件名称
            if (strlen($fileInfo['name']) > 128) {
                $name = substr($fileInfo['name'], 0, 123);
                $nameEnd = substr($fileInfo['name'], strlen($fileInfo['name'])-5, strlen($fileInfo['name']));
                $fileInfo['name'] = $name . $nameEnd;
            }

            // 4、写入数据库中
            $file = File::create([
                'cid'         => $cid,
                'type'        => FileEnum::IMAGE_TYPE,
                'name'        => $fileInfo['name'],
                'uri'         => $saveDir . '/' . str_replace("\\","/", $fileName),
                'source'      => $source,
                'source_id'   => $sourceId,
                'create_time' => time(),
            ]);

            // 5、返回结果
            return [
                'id'   => $file['id'],
                'cid'  => $file['cid'],
                'type' => $file['type'],
                'name' => $file['name'],
                'uri'  => FileService::getFileUrl($file['uri']),
                'url'  => $file['uri']
            ];

        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        } finally {
            if ($shouldCleanupOptimizedFile && $optimizedUploadPath !== '' && is_file($optimizedUploadPath)) {
                @unlink($optimizedUploadPath);
            }
        }
    }


    /**
     * @notes 视频上传
     * @param $cid
     * @param int $user_id
     * @param string $saveDir
     * @return array
     * @throws Exception
     * @author 段誉
     * @date 2021/12/29 16:32
     */
    public static function video($cid, int $sourceId = 0, int $source = FileEnum::SOURCE_ADMIN, string $saveDir = 'uploads/video')
    {
        try {
            $config = [
                'default' => ConfigService::get('storage', 'default', 'local'),
                'engine'  => ConfigService::get('storage') ?? ['local'=>[]],
            ];

            // 2、执行文件上传
            $StorageDriver = new StorageDriver($config);
            $StorageDriver->setUploadFile('file');
            $fileName = $StorageDriver->getFileName();
            $fileInfo = $StorageDriver->getFileInfo();

            // 校验上传文件后缀
            if (!in_array(strtolower($fileInfo['ext']), config('project.file_video'))) {
                throw new Exception("上传视频不允许上传". $fileInfo['ext'] . "文件");
            }
            self::guardFileSize($fileInfo, self::MAX_VIDEO_SIZE, '视频');

            // 上传文件
            $saveDir = self::getUploadUrl($saveDir);
            if (!$StorageDriver->upload($saveDir)) {
                throw new Exception($StorageDriver->getError());
            }

            // 3、处理文件名称
            if (strlen($fileInfo['name']) > 128) {
                $name = substr($fileInfo['name'], 0, 123);
                $nameEnd = substr($fileInfo['name'], strlen($fileInfo['name'])-5, strlen($fileInfo['name']));
                $fileInfo['name'] = $name . $nameEnd;
            }

            // 4、写入数据库中
            $file = File::create([
                'cid'         => $cid,
                'type'        => FileEnum::VIDEO_TYPE,
                'name'        => $fileInfo['name'],
                'uri'         => $saveDir . '/' . str_replace("\\","/", $fileName),
                'source'      => $source,
                'source_id'   => $sourceId,
                'create_time' => time(),
            ]);

            // 5、返回结果
            return [
                'id'   => $file['id'],
                'cid'  => $file['cid'],
                'type' => $file['type'],
                'name' => $file['name'],
                'uri'  => FileService::getFileUrl($file['uri']),
                'url'  => $file['uri']
            ];

        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * @notes 上传文件
     * @param $cid
     * @param int $sourceId
     * @param int $source
     * @param string $saveDir
     * @return array
     * @throws Exception
     * @author dw
     * @date 2023/06/26
     */
    public static function file($cid, int $sourceId = 0, int $source = FileEnum::SOURCE_ADMIN, string $saveDir = 'uploads/file')
    {
        try {
            $config = [
                'default' => ConfigService::get('storage', 'default', 'local'),
                'engine'  => ConfigService::get('storage') ?? [ 'local' => [] ],
            ];

            // 2、执行文件上传
            $StorageDriver = new StorageDriver($config);
            $StorageDriver->setUploadFile('file');
            $fileName = $StorageDriver->getFileName();
            $fileInfo = $StorageDriver->getFileInfo();

            // 校验上传文件后缀
            if (!in_array(strtolower($fileInfo['ext']), config('project.file_file'))) {
                throw new Exception("上传文件不允许上传" . $fileInfo['ext'] . "文件");
            }
            self::guardFileSize($fileInfo, self::MAX_FILE_SIZE, '文件');

            // 上传文件
            $saveDir = self::getUploadUrl($saveDir);
            if (!$StorageDriver->upload($saveDir)) {
                throw new Exception($StorageDriver->getError());
            }

            // 3、处理文件名称
            if (strlen($fileInfo['name']) > 128) {
                $name = substr($fileInfo['name'], 0, 123);
                $nameEnd = substr($fileInfo['name'], strlen($fileInfo['name']) - 5, strlen($fileInfo['name']));
                $fileInfo['name'] = $name . $nameEnd;
            }

            // 4、写入数据库中
            $file = File::create([
                'cid'         => $cid,
                'type'        => FileEnum::FILE_TYPE,
                'name'        => $fileInfo['name'],
                'uri'         => $saveDir . '/' . str_replace("\\", "/", $fileName),
                'source'      => $source,
                'source_id'   => $sourceId,
                'create_time' => time(),
            ]);

            // 5、返回结果
            return [
                'id'   => $file['id'],
                'cid'  => $file['cid'],
                'type' => $file['type'],
                'name' => $file['name'],
                'uri'  => FileService::getFileUrl($file['uri']),
                'url'  => $file['uri']
            ];

        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * @notes 上传音频（含时长与波形元数据）
     * @param $cid
     * @param int $sourceId
     * @param int $source
     * @param string $saveDir
     * @param array $audioMeta
     * @return array
     * @throws Exception
     */
    public static function audio($cid, int $sourceId = 0, int $source = FileEnum::SOURCE_ADMIN, string $saveDir = 'uploads/audio', array $audioMeta = []): array
    {
        try {
            $config = [
                'default' => ConfigService::get('storage', 'default', 'local'),
                'engine'  => ConfigService::get('storage') ?? [ 'local' => [] ],
            ];

            // 2、执行文件上传
            $StorageDriver = new StorageDriver($config);
            $StorageDriver->setUploadFile('file');
            $fileName = $StorageDriver->getFileName();
            $fileInfo = $StorageDriver->getFileInfo();

            // 校验上传文件后缀
            if (!in_array(strtolower($fileInfo['ext']), config('project.file_audio'))) {
                throw new Exception("上传音频不允许上传" . $fileInfo['ext'] . "文件");
            }
            self::guardFileSize($fileInfo, self::MAX_AUDIO_SIZE, '音频');

            // 上传文件
            $saveDir = self::getUploadUrl($saveDir);
            if (!$StorageDriver->upload($saveDir)) {
                throw new Exception($StorageDriver->getError());
            }

            // 3、处理文件名称
            if (strlen($fileInfo['name']) > 128) {
                $name = substr($fileInfo['name'], 0, 123);
                $nameEnd = substr($fileInfo['name'], strlen($fileInfo['name']) - 5, strlen($fileInfo['name']));
                $fileInfo['name'] = $name . $nameEnd;
            }

            // 4、解析音频元数据
            $durationSec = max(0, (int)($audioMeta['duration_sec'] ?? 0));
            $peaks = self::normalizeWaveformPeaks($audioMeta['waveform_peaks'] ?? ($audioMeta['waveform_peaks_json'] ?? []));
            $waveformStatus = self::normalizeWaveformStatus($audioMeta['waveform_status'] ?? '', $peaks);
            $peaksJson = !empty($peaks) ? json_encode($peaks, JSON_UNESCAPED_UNICODE) : null;

            // 5、写入数据库中
            $file = File::create([
                'cid'                 => $cid,
                'type'                => FileEnum::AUDIO_TYPE,
                'name'                => $fileInfo['name'],
                'uri'                 => $saveDir . '/' . str_replace("\\", "/", $fileName),
                'source'              => $source,
                'source_id'           => $sourceId,
                'duration_sec'        => $durationSec,
                'waveform_peaks_json' => $peaksJson,
                'waveform_status'     => $waveformStatus,
                'create_time'         => time(),
            ]);

            // 6、返回结果
            return [
                'id'              => $file['id'],
                'cid'             => $file['cid'],
                'type'            => $file['type'],
                'name'            => $file['name'],
                'uri'             => FileService::getFileUrl($file['uri']),
                'url'             => $file['uri'],
                'duration_sec'    => $durationSec,
                'waveform_peaks'  => $peaks,
                'waveform_status' => $waveformStatus,
            ];

        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * @notes 上传地址
     * @param $saveDir
     * @return string
     * @author dw
     * @date 2023/06/26
     */
    private static function getUploadUrl($saveDir):string
    {
        return $saveDir . '/' . date('Ymd');
    }
}
