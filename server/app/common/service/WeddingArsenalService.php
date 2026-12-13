<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 我的婚礼军火库核心服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\FileEnum;
use app\common\model\file\File;
use app\common\model\wedding\StaffCeremonyBlockTpl;
use app\common\model\wedding\StaffCeremonyFlowTpl;
use app\common\model\wedding\StaffDayPlanTpl;
use app\common\model\wedding\StaffMusicTrack;

/**
 * 我的婚礼军火库 / 门店公共母版库
 *
 * 纯确定性逻辑（零 AI）：变量渲染、Cue 点清洗、母版 CRUD、版权与权限隔离、
 * 平台内置免版权预设的幂等导入。
 *
 * Class WeddingArsenalService
 * @package app\common\service
 */
class WeddingArsenalService
{
    /** 主持人设计文案支持的变量清单 */
    public const TEMPLATE_VARIABLES = [
        '{groom_name}' => '新郎姓名',
        '{bride_name}' => '新娘姓名',
        '{groom_parents}' => '男方父母称呼',
        '{bride_parents}' => '女方父母称呼',
        '{service_date}' => '婚期日期',
        '{venue_name}' => '婚礼酒店/场地',
    ];

    private const SCOPE_ALL = 'all';
    private const SCOPE_PLATFORM = 'platform';
    private const SCOPE_STAFF = 'staff';

    // ------------------------------------------------------------------
    // 纯函数：变量渲染与 Cue 点清洗
    // ------------------------------------------------------------------

    /**
     * @notes 将 {key} 替换为 $vars[key]；空值或未提供时保留原占位符
     * @param string $template
     * @param array $vars 支持 key 带或不带大括号
     */
    public static function renderVariables(string $template, array $vars): string
    {
        if ($template === '' || empty($vars)) {
            return $template;
        }

        return (string)preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', static function (array $matches) use ($vars): string {
            $name = $matches[1];
            $value = null;
            if (array_key_exists($name, $vars)) {
                $value = $vars[$name];
            } elseif (array_key_exists('{' . $name . '}', $vars)) {
                $value = $vars['{' . $name . '}'];
            }

            if ($value === null) {
                return $matches[0];
            }
            if (is_array($value)) {
                $value = implode('、', array_map(static fn ($item): string => trim((string)$item), $value));
            }
            $value = trim((string)$value);

            return $value === '' ? $matches[0] : $value;
        }, $template);
    }

    /**
     * @notes 提取模板中不在标准变量清单内的占位符（去重，保留大括号形式）
     * @return string[]
     */
    public static function extractUnknownVariables(string $template): array
    {
        if ($template === '') {
            return [];
        }
        if (!preg_match_all('/\{[a-zA-Z0-9_]+\}/', $template, $matches)) {
            return [];
        }

        $known = array_keys(self::TEMPLATE_VARIABLES);
        $unknown = [];
        foreach ($matches[0] as $placeholder) {
            if (!in_array($placeholder, $known, true) && !in_array($placeholder, $unknown, true)) {
                $unknown[] = $placeholder;
            }
        }
        return $unknown;
    }

    /**
     * @notes 清洗 Cue 点数组：保留 {sec,label,action_tip}，按 sec 升序，可按音频时长限幅
     * @param mixed $rawCues
     * @param int $durationSec
     * @return array<int, array{sec:int,label:string,action_tip:string}>
     */
    public static function normalizeCues($rawCues, int $durationSec = 0): array
    {
        if (is_string($rawCues) && trim($rawCues) !== '') {
            $decoded = json_decode($rawCues, true);
            $rawCues = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($rawCues)) {
            return [];
        }

        $durationSec = max(0, $durationSec);
        $cues = [];
        foreach ($rawCues as $cue) {
            if (!is_array($cue)) {
                continue;
            }
            $sec = max(0, (int)($cue['sec'] ?? 0));
            if ($durationSec > 0) {
                $sec = min($sec, $durationSec);
            }
            $cues[] = [
                'sec' => $sec,
                'label' => trim((string)($cue['label'] ?? '')),
                'action_tip' => trim((string)($cue['action_tip'] ?? '')),
            ];
        }

        usort($cues, static fn (array $a, array $b): int => $a['sec'] <=> $b['sec']);
        return $cues;
    }

    // ------------------------------------------------------------------
    // 总览
    // ------------------------------------------------------------------

    /**
     * @notes 军火库总览：各表数量统计、变量与枚举选项
     */
    public static function overview(string $ownerType, int $staffId): array
    {
        $ownerType = self::normalizeOwnerType($ownerType);
        $isStaff = $ownerType === StaffMusicTrack::OWNER_STAFF;
        $staffId = $isStaff ? max(0, $staffId) : 0;

        $counts = static function (string $modelClass) use ($isStaff, $staffId): array {
            $platformQuery = $modelClass::where('owner_type', StaffMusicTrack::OWNER_PLATFORM);
            if ($isStaff) {
                $platformQuery->where('status', StaffMusicTrack::STATUS_ENABLED);
            }
            $platform = (int)$platformQuery->count();
            $staff = $isStaff
                ? (int)$modelClass::where('owner_type', StaffMusicTrack::OWNER_STAFF)->where('staff_id', $staffId)->count()
                : 0;

            return [
                'platform' => $platform,
                'staff' => $staff,
                'total' => $platform + $staff,
            ];
        };

        $variables = [];
        foreach (self::TEMPLATE_VARIABLES as $key => $label) {
            $variables[] = ['key' => $key, 'label' => $label];
        }

        return [
            'tracks' => $counts(StaffMusicTrack::class),
            'blocks' => $counts(StaffCeremonyBlockTpl::class),
            'flows' => $counts(StaffCeremonyFlowTpl::class),
            'day_plans' => $counts(StaffDayPlanTpl::class),
            'variables' => $variables,
            'act_options' => StaffCeremonyBlockTpl::getActOptions(),
            'day_plan_type_options' => StaffDayPlanTpl::getTypeOptions(),
            'module_key_options' => StaffDayPlanTpl::getModuleKeyOptions(),
        ];
    }

    // ------------------------------------------------------------------
    // 列表查询（含版权与权限隔离）
    // ------------------------------------------------------------------

    /**
     * @notes 配乐曲库列表
     */
    public static function listTracks(array $filters, string $viewerOwnerType, int $viewerStaffId): array
    {
        $viewer = self::normalizeViewer($viewerOwnerType, $viewerStaffId);

        return self::runList(
            StaffMusicTrack::class,
            static function ($query) use ($filters, $viewer) {
                self::applyOwnership($query, $viewer, $filters['scope'] ?? self::SCOPE_ALL);
                self::applyStatus($query, $filters);
                self::applyKeyword($query, $filters, ['title', 'subtitle']);
                return $query;
            },
            $filters,
            static function (array $row) use ($viewer): array {
                $item = StaffMusicTrack::formatRow($row);
                $item['can_edit'] = self::canEdit($viewer, $item);
                return $item;
            }
        );
    }

    /**
     * @notes 仪式环节积木母版列表
     */
    public static function listBlockTpls(array $filters, string $viewerOwnerType, int $viewerStaffId): array
    {
        $viewer = self::normalizeViewer($viewerOwnerType, $viewerStaffId);

        return self::runList(
            StaffCeremonyBlockTpl::class,
            static function ($query) use ($filters, $viewer) {
                self::applyOwnership($query, $viewer, $filters['scope'] ?? self::SCOPE_ALL);
                self::applyStatus($query, $filters);
                self::applyKeyword($query, $filters, ['block_title', 'action_prompt', 'mc_design_tpl']);
                $actCode = trim((string)($filters['act_code'] ?? ''));
                if ($actCode !== '' && isset(StaffCeremonyBlockTpl::ACT_CODES[$actCode])) {
                    $query->where('act_code', $actCode);
                }
                return $query;
            },
            $filters,
            static function (array $row) use ($viewer): array {
                $item = StaffCeremonyBlockTpl::formatRow($row);
                $item['can_edit'] = self::canEdit($viewer, $item);
                return $item;
            }
        );
    }

    /**
     * @notes 整场仪式组合母版列表
     */
    public static function listFlowTpls(array $filters, string $viewerOwnerType, int $viewerStaffId): array
    {
        $viewer = self::normalizeViewer($viewerOwnerType, $viewerStaffId);

        return self::runList(
            StaffCeremonyFlowTpl::class,
            static function ($query) use ($filters, $viewer) {
                self::applyOwnership($query, $viewer, $filters['scope'] ?? self::SCOPE_ALL);
                self::applyStatus($query, $filters);
                self::applyKeyword($query, $filters, ['tpl_name', 'style_tag']);
                return $query;
            },
            $filters,
            static fn (array $row): array => StaffCeremonyFlowTpl::formatRow($row)
        );
    }

    /**
     * @notes 管家全天母版列表
     */
    public static function listDayPlanTpls(array $filters, string $viewerOwnerType, int $viewerStaffId): array
    {
        $viewer = self::normalizeViewer($viewerOwnerType, $viewerStaffId);

        return self::runList(
            StaffDayPlanTpl::class,
            static function ($query) use ($filters, $viewer) {
                self::applyOwnership($query, $viewer, $filters['scope'] ?? self::SCOPE_ALL);
                self::applyStatus($query, $filters);
                self::applyKeyword($query, $filters, ['tpl_name', 'module_key']);
                $tplType = trim((string)($filters['tpl_type'] ?? ''));
                if ($tplType !== '' && isset(StaffDayPlanTpl::TYPES[$tplType])) {
                    $query->where('tpl_type', $tplType);
                }
                $moduleKey = trim((string)($filters['module_key'] ?? ''));
                if ($moduleKey !== '') {
                    $query->where('module_key', $moduleKey);
                }
                return $query;
            },
            $filters,
            static fn (array $row): array => StaffDayPlanTpl::formatRow($row)
        );
    }

    // ------------------------------------------------------------------
    // 配乐曲库 CRUD
    // ------------------------------------------------------------------

    /**
     * @notes 保存曲目（id>0 更新，否则新建）
     */
    public static function saveTrack(array $params, string $ownerType, int $staffId): array
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $id = (int)($params['id'] ?? 0);

        $title = trim((string)($params['title'] ?? ''));
        $audioUrl = trim((string)($params['audio_url'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException('请填写曲目名称');
        }
        if ($audioUrl === '') {
            throw new \RuntimeException('请上传音频文件');
        }

        $cues = self::normalizeCues($params['default_cues'] ?? ($params['default_cues_json'] ?? []));
        $durationSec = max(0, (int)($params['duration_sec'] ?? 0));
        if ($durationSec === 0 && !empty($cues)) {
            $durationSec = (int)max(array_column($cues, 'sec'));
        }

        $storedAudioUrl = FileService::setFileUrl($audioUrl);

        // 关联素材库音频（type=40）：校验 uri 一致性，缺失时按 uri 自动回填
        $audioFileId = max(0, (int)($params['audio_file_id'] ?? 0));
        $audioFile = null;
        if ($audioFileId > 0) {
            $audioFile = File::where('id', $audioFileId)->where('type', FileEnum::AUDIO_TYPE)->find();
            if (!$audioFile
                || ltrim((string)$audioFile['uri'], '/') !== ltrim((string)$storedAudioUrl, '/')
            ) {
                $audioFileId = 0;
                $audioFile = null;
            }
        }
        if ($audioFileId === 0 && $storedAudioUrl !== '') {
            $matchedFile = File::where('uri', $storedAudioUrl)
                ->where('type', FileEnum::AUDIO_TYPE)
                ->order('id', 'desc')
                ->find();
            if ($matchedFile) {
                $audioFileId = (int)$matchedFile['id'];
                $audioFile = $matchedFile;
            }
        }

        $inputPeaks = UploadService::normalizeWaveformPeaks($params['waveform_peaks'] ?? ($params['waveform_peaks_json'] ?? []));
        $peaks = $inputPeaks;
        $waveformStatus = UploadService::normalizeWaveformStatus($params['waveform_status'] ?? '', $peaks);

        // 入参无波形时从关联素材继承，实现一次解析、跨曲目复用
        if (empty($peaks) && $audioFile) {
            $filePeaks = UploadService::normalizeWaveformPeaks($audioFile['waveform_peaks_json'] ?? []);
            if (!empty($filePeaks)) {
                $peaks = $filePeaks;
                $waveformStatus = UploadService::normalizeWaveformStatus($audioFile['waveform_status'] ?? '', $peaks);
                if ($durationSec === 0) {
                    $durationSec = max(0, (int)($audioFile['duration_sec'] ?? 0));
                }
            }
        }

        // 入参带真实波形时回写素材，供同素材其他曲目复用
        if (!empty($inputPeaks) && $audioFile) {
            $filePeaks = UploadService::normalizeWaveformPeaks($audioFile['waveform_peaks_json'] ?? []);
            if ($waveformStatus === 'ready' || empty($filePeaks)) {
                $fileData = [
                    'waveform_peaks_json' => self::encodeJson($inputPeaks),
                    'waveform_status' => $waveformStatus,
                    'update_time' => time(),
                ];
                if ($durationSec > 0) {
                    $fileData['duration_sec'] = $durationSec;
                }
                File::where('id', $audioFileId)->update($fileData);
            }
        }

        $data = [
            'title' => $title,
            'subtitle' => trim((string)($params['subtitle'] ?? '')),
            'audio_url' => $storedAudioUrl,
            'audio_file_id' => $audioFileId,
            'duration_sec' => $durationSec,
            'mood_image_url' => self::normalizeFileUrl($params['mood_image_url'] ?? ''),
            'default_cues_json' => self::encodeJson($cues),
            'scene_tags' => implode(',', StaffMusicTrack::decodeTags($params['scene_tags'] ?? '')),
            'sort' => max(0, min(9999, (int)($params['sort'] ?? 0))),
            'status' => self::normalizeStatus($params['status'] ?? StaffMusicTrack::STATUS_ENABLED),
            'update_time' => time(),
        ];

        if ($id > 0) {
            $row = self::findOwnedRow(StaffMusicTrack::class, $id, $ownerType, $staffId);
            $audioUrlChanged = ltrim((string)($row['audio_url'] ?? ''), '/') !== ltrim((string)$storedAudioUrl, '/');
            if (!$audioUrlChanged && empty($inputPeaks)) {
                // 未换音频且未传新波形：保留原记录波形，避免被清空
            } elseif (!empty($peaks)) {
                $data['waveform_peaks_json'] = self::encodeJson($peaks);
                $data['waveform_status'] = $waveformStatus;
            } else {
                $data['waveform_peaks_json'] = null;
                $data['waveform_status'] = '';
            }
            StaffMusicTrack::where('id', (int)$row['id'])->update($data);
            $id = (int)$row['id'];
        } else {
            $data['waveform_peaks_json'] = !empty($peaks) ? self::encodeJson($peaks) : null;
            $data['waveform_status'] = $waveformStatus;
            $data['owner_type'] = $ownerType;
            $data['staff_id'] = $staffId;
            $data['create_time'] = time();
            $id = (int)StaffMusicTrack::create($data)->getKey();
        }

        $fresh = StaffMusicTrack::where('id', $id)->find();
        if (!$fresh) {
            throw new \RuntimeException('曲目保存失败');
        }
        return StaffMusicTrack::formatRow($fresh->toArray());
    }

    /**
     * @notes 删除曲目
     */
    public static function deleteTrack(int $id, string $ownerType, int $staffId): void
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $row = self::findOwnedRow(StaffMusicTrack::class, $id, $ownerType, $staffId);
        StaffMusicTrack::where('id', (int)$row['id'])->find()->delete();
    }

    // ------------------------------------------------------------------
    // 仪式环节积木 CRUD
    // ------------------------------------------------------------------

    /**
     * @notes 保存仪式环节积木（id>0 更新，否则新建）
     */
    public static function saveBlockTpl(array $params, string $ownerType, int $staffId): array
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $id = (int)($params['id'] ?? 0);

        $blockTitle = trim((string)($params['block_title'] ?? ''));
        if ($blockTitle === '') {
            throw new \RuntimeException('请填写环节积木标题');
        }
        $actCode = trim((string)($params['act_code'] ?? 'act1'));
        if (!isset(StaffCeremonyBlockTpl::ACT_CODES[$actCode])) {
            throw new \RuntimeException('幕次参数错误');
        }

        $candidateIds = [];
        foreach ((array)($params['candidate_track_ids'] ?? []) as $trackId) {
            $trackId = (int)$trackId;
            if ($trackId > 0 && !in_array($trackId, $candidateIds, true)) {
                $candidateIds[] = $trackId;
            }
        }

        $directorCue = $params['director_cue'] ?? [];
        if (is_string($directorCue) && trim($directorCue) !== '') {
            $decoded = json_decode($directorCue, true);
            $directorCue = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($directorCue)) {
            $directorCue = [];
        }
        $propTags = [];
        foreach ((array)($directorCue['prop_tags'] ?? []) as $propTag) {
            $value = trim((string)$propTag);
            if ($value !== '' && !in_array($value, $propTags, true)) {
                $propTags[] = $value;
            }
        }

        $linkedKeys = [];
        foreach ((array)($params['linked_material_keys'] ?? []) as $key) {
            $value = trim((string)$key);
            if ($value !== '' && !in_array($value, $linkedKeys, true)) {
                $linkedKeys[] = $value;
            }
        }

        $data = [
            'act_code' => $actCode,
            'block_title' => $blockTitle,
            'action_prompt' => trim((string)($params['action_prompt'] ?? '')),
            'mc_design_tpl' => (string)($params['mc_design_tpl'] ?? ''),
            'mood_image_url' => self::normalizeFileUrl($params['mood_image_url'] ?? ''),
            'default_track_id' => max(0, (int)($params['default_track_id'] ?? 0)),
            'candidate_track_ids_json' => self::encodeJson($candidateIds),
            'director_cue_json' => self::encodeJson([
                'standby_tip' => trim((string)($directorCue['standby_tip'] ?? '')),
                'light_tip' => trim((string)($directorCue['light_tip'] ?? '')),
                'mic_tip' => trim((string)($directorCue['mic_tip'] ?? '')),
                'prop_tags' => $propTags,
            ]),
            'linked_material_keys_json' => self::encodeJson($linkedKeys),
            'sort' => max(0, min(9999, (int)($params['sort'] ?? 0))),
            'status' => self::normalizeStatus($params['status'] ?? StaffMusicTrack::STATUS_ENABLED),
            'update_time' => time(),
        ];

        if ($id > 0) {
            $row = self::findOwnedRow(StaffCeremonyBlockTpl::class, $id, $ownerType, $staffId);
            StaffCeremonyBlockTpl::where('id', (int)$row['id'])->update($data);
            $id = (int)$row['id'];
        } else {
            $data['owner_type'] = $ownerType;
            $data['staff_id'] = $staffId;
            $data['create_time'] = time();
            $id = (int)StaffCeremonyBlockTpl::create($data)->getKey();
        }

        $fresh = StaffCeremonyBlockTpl::where('id', $id)->find();
        if (!$fresh) {
            throw new \RuntimeException('环节积木保存失败');
        }
        return StaffCeremonyBlockTpl::formatRow($fresh->toArray());
    }

    /**
     * @notes 删除仪式环节积木
     */
    public static function deleteBlockTpl(int $id, string $ownerType, int $staffId): void
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $row = self::findOwnedRow(StaffCeremonyBlockTpl::class, $id, $ownerType, $staffId);
        StaffCeremonyBlockTpl::where('id', (int)$row['id'])->find()->delete();
    }

    // ------------------------------------------------------------------
    // 整场仪式组合母版 CRUD
    // ------------------------------------------------------------------

    /**
     * @notes 保存整场仪式组合母版（id>0 更新，否则新建）
     */
    public static function saveFlowTpl(array $params, string $ownerType, int $staffId): array
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $id = (int)($params['id'] ?? 0);

        $tplName = trim((string)($params['tpl_name'] ?? ''));
        if ($tplName === '') {
            throw new \RuntimeException('请填写母版名称');
        }

        $data = [
            'tpl_name' => $tplName,
            'style_tag' => trim((string)($params['style_tag'] ?? '')),
            'acts_schema_json' => self::encodeJson($params['acts_schema'] ?? []),
            'is_default' => (int)($params['is_default'] ?? 0) === 1 ? 1 : 0,
            'sort' => max(0, min(9999, (int)($params['sort'] ?? 0))),
            'status' => self::normalizeStatus($params['status'] ?? StaffMusicTrack::STATUS_ENABLED),
            'update_time' => time(),
        ];

        if ($id > 0) {
            $row = self::findOwnedRow(StaffCeremonyFlowTpl::class, $id, $ownerType, $staffId);
            StaffCeremonyFlowTpl::where('id', (int)$row['id'])->update($data);
            $id = (int)$row['id'];
        } else {
            $data['owner_type'] = $ownerType;
            $data['staff_id'] = $staffId;
            $data['create_time'] = time();
            $id = (int)StaffCeremonyFlowTpl::create($data)->getKey();
        }

        $fresh = StaffCeremonyFlowTpl::where('id', $id)->find();
        if (!$fresh) {
            throw new \RuntimeException('母版保存失败');
        }
        return StaffCeremonyFlowTpl::formatRow($fresh->toArray());
    }

    /**
     * @notes 删除整场仪式组合母版
     */
    public static function deleteFlowTpl(int $id, string $ownerType, int $staffId): void
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $row = self::findOwnedRow(StaffCeremonyFlowTpl::class, $id, $ownerType, $staffId);
        StaffCeremonyFlowTpl::where('id', (int)$row['id'])->find()->delete();
    }

    // ------------------------------------------------------------------
    // 管家全天母版 CRUD
    // ------------------------------------------------------------------

    /**
     * @notes 保存管家全天母版（id>0 更新，否则新建）
     */
    public static function saveDayPlanTpl(array $params, string $ownerType, int $staffId): array
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $id = (int)($params['id'] ?? 0);

        $tplName = trim((string)($params['tpl_name'] ?? ''));
        if ($tplName === '') {
            throw new \RuntimeException('请填写母版名称');
        }
        $tplType = trim((string)($params['tpl_type'] ?? StaffDayPlanTpl::TYPE_TIMELINE_MODULE));
        if (!isset(StaffDayPlanTpl::TYPES[$tplType])) {
            throw new \RuntimeException('母版类型参数错误');
        }

        $data = [
            'tpl_type' => $tplType,
            'module_key' => trim((string)($params['module_key'] ?? '')),
            'tpl_name' => $tplName,
            'content_json' => self::encodeJson($params['content'] ?? []),
            'sort' => max(0, min(9999, (int)($params['sort'] ?? 0))),
            'status' => self::normalizeStatus($params['status'] ?? StaffMusicTrack::STATUS_ENABLED),
            'update_time' => time(),
        ];

        if ($id > 0) {
            $row = self::findOwnedRow(StaffDayPlanTpl::class, $id, $ownerType, $staffId);
            StaffDayPlanTpl::where('id', (int)$row['id'])->update($data);
            $id = (int)$row['id'];
        } else {
            $data['owner_type'] = $ownerType;
            $data['staff_id'] = $staffId;
            $data['create_time'] = time();
            $id = (int)StaffDayPlanTpl::create($data)->getKey();
        }

        $fresh = StaffDayPlanTpl::where('id', $id)->find();
        if (!$fresh) {
            throw new \RuntimeException('母版保存失败');
        }
        return StaffDayPlanTpl::formatRow($fresh->toArray());
    }

    /**
     * @notes 删除管家全天母版
     */
    public static function deleteDayPlanTpl(int $id, string $ownerType, int $staffId): void
    {
        [$ownerType, $staffId] = self::normalizeOwnerContext($ownerType, $staffId);
        $row = self::findOwnedRow(StaffDayPlanTpl::class, $id, $ownerType, $staffId);
        StaffDayPlanTpl::where('id', (int)$row['id'])->find()->delete();
    }

    // ------------------------------------------------------------------
    // 复制到我的曲库 / 母版库
    // ------------------------------------------------------------------

    /**
     * @notes 将平台公共母版或本人记录复制为本人私有母版
     * @param string $kind track / block / flow / day_plan
     */
    public static function cloneToStaff(string $kind, int $sourceId, int $staffId): array
    {
        if ($staffId <= 0) {
            throw new \RuntimeException('未绑定服务人员档案');
        }

        switch ($kind) {
            case 'track':
                $source = self::findVisibleRow(StaffMusicTrack::class, $sourceId, $staffId);
                $data = $source;
                unset($data['id'], $data['create_time'], $data['update_time'], $data['delete_time']);
                $data['title'] = self::copyTitle((string)$source['title']);
                $data['owner_type'] = StaffMusicTrack::OWNER_STAFF;
                $data['staff_id'] = $staffId;
                $data['create_time'] = time();
                $data['update_time'] = time();
                $newId = (int)StaffMusicTrack::create($data)->getKey();
                $fresh = StaffMusicTrack::where('id', $newId)->find();
                return StaffMusicTrack::formatRow($fresh ? $fresh->toArray() : $data);

            case 'block':
                $source = self::findVisibleRow(StaffCeremonyBlockTpl::class, $sourceId, $staffId);
                $data = $source;
                unset($data['id'], $data['create_time'], $data['update_time'], $data['delete_time']);
                $data['block_title'] = self::copyTitle((string)$source['block_title']);
                $data['owner_type'] = StaffCeremonyBlockTpl::OWNER_STAFF;
                $data['staff_id'] = $staffId;
                $data['create_time'] = time();
                $data['update_time'] = time();
                $newId = (int)StaffCeremonyBlockTpl::create($data)->getKey();
                $fresh = StaffCeremonyBlockTpl::where('id', $newId)->find();
                return StaffCeremonyBlockTpl::formatRow($fresh ? $fresh->toArray() : $data);

            case 'flow':
                $source = self::findVisibleRow(StaffCeremonyFlowTpl::class, $sourceId, $staffId);
                $data = $source;
                unset($data['id'], $data['create_time'], $data['update_time'], $data['delete_time']);
                $data['tpl_name'] = self::copyTitle((string)$source['tpl_name']);
                $data['is_default'] = 0;
                $data['owner_type'] = StaffCeremonyFlowTpl::OWNER_STAFF;
                $data['staff_id'] = $staffId;
                $data['create_time'] = time();
                $data['update_time'] = time();
                $newId = (int)StaffCeremonyFlowTpl::create($data)->getKey();
                $fresh = StaffCeremonyFlowTpl::where('id', $newId)->find();
                return StaffCeremonyFlowTpl::formatRow($fresh ? $fresh->toArray() : $data);

            case 'day_plan':
                $source = self::findVisibleRow(StaffDayPlanTpl::class, $sourceId, $staffId);
                $data = $source;
                unset($data['id'], $data['create_time'], $data['update_time'], $data['delete_time']);
                $data['tpl_name'] = self::copyTitle((string)$source['tpl_name']);
                $data['owner_type'] = StaffDayPlanTpl::OWNER_STAFF;
                $data['staff_id'] = $staffId;
                $data['create_time'] = time();
                $data['update_time'] = time();
                $newId = (int)StaffDayPlanTpl::create($data)->getKey();
                $fresh = StaffDayPlanTpl::where('id', $newId)->find();
                return StaffDayPlanTpl::formatRow($fresh ? $fresh->toArray() : $data);

            default:
                throw new \RuntimeException('不支持的母版类型');
        }
    }

    // ------------------------------------------------------------------
    // 平台内置免版权预设母版导入（幂等）
    // ------------------------------------------------------------------

    /**
     * @notes 幂等导入平台内置免版权预设母版
     * @return array{blocks_added:int,flows_added:int,day_plans_added:int}
     */
    public static function importPlatformDefaults(): array
    {
        $now = time();
        $blocksAdded = 0;
        $flowsAdded = 0;
        $dayPlansAdded = 0;

        foreach (self::defaultBlocks() as $block) {
            $exists = StaffCeremonyBlockTpl::where('owner_type', StaffCeremonyBlockTpl::OWNER_PLATFORM)
                ->where('block_title', $block['block_title'])
                ->find();
            if ($exists) {
                continue;
            }
            $block['owner_type'] = StaffCeremonyBlockTpl::OWNER_PLATFORM;
            $block['staff_id'] = 0;
            $block['create_time'] = $now;
            $block['update_time'] = $now;
            StaffCeremonyBlockTpl::create($block);
            $blocksAdded++;
        }

        foreach (self::defaultFlows() as $flow) {
            $exists = StaffCeremonyFlowTpl::where('owner_type', StaffCeremonyFlowTpl::OWNER_PLATFORM)
                ->where('tpl_name', $flow['tpl_name'])
                ->find();
            if ($exists) {
                continue;
            }
            $flow['owner_type'] = StaffCeremonyFlowTpl::OWNER_PLATFORM;
            $flow['staff_id'] = 0;
            $flow['create_time'] = $now;
            $flow['update_time'] = $now;
            StaffCeremonyFlowTpl::create($flow);
            $flowsAdded++;
        }

        foreach (self::defaultDayPlans() as $dayPlan) {
            $exists = StaffDayPlanTpl::where('owner_type', StaffDayPlanTpl::OWNER_PLATFORM)
                ->where('tpl_name', $dayPlan['tpl_name'])
                ->find();
            if ($exists) {
                continue;
            }
            $dayPlan['owner_type'] = StaffDayPlanTpl::OWNER_PLATFORM;
            $dayPlan['staff_id'] = 0;
            $dayPlan['create_time'] = $now;
            $dayPlan['update_time'] = $now;
            StaffDayPlanTpl::create($dayPlan);
            $dayPlansAdded++;
        }

        return [
            'blocks_added' => $blocksAdded,
            'flows_added' => $flowsAdded,
            'day_plans_added' => $dayPlansAdded,
        ];
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    /**
     * @notes 统一分页查询
     */
    private static function runList(string $modelClass, callable $configure, array $filters, callable $format): array
    {
        $count = (int)$configure($modelClass::where([]))->count();

        $query = $configure($modelClass::where([]));
        $query->order('sort', 'desc')->order('id', 'desc');

        if (!empty($filters['all']) && (int)$filters['all'] === 1) {
            $rows = $query->select()->toArray();
        } else {
            $page = max(1, (int)($filters['page'] ?? 1));
            $limit = (int)($filters['limit'] ?? 20);
            $limit = max(1, min(200, $limit));
            $rows = $query->page($page, $limit)->select()->toArray();
        }

        $lists = [];
        foreach ($rows as $row) {
            $lists[] = $format($row);
        }

        return ['lists' => $lists, 'count' => $count];
    }

    /**
     * @notes 按视角套用版权与权限隔离
     * @param array{owner_type:string,staff_id:int} $viewer
     */
    private static function applyOwnership($query, array $viewer, string $scope): void
    {
        $scope = in_array($scope, [self::SCOPE_ALL, self::SCOPE_PLATFORM, self::SCOPE_STAFF], true)
            ? $scope
            : self::SCOPE_ALL;
        $isPlatformViewer = $viewer['owner_type'] === StaffMusicTrack::OWNER_PLATFORM;

        if ($scope === self::SCOPE_STAFF) {
            $query->where('owner_type', StaffMusicTrack::OWNER_STAFF);
            $query->where('staff_id', $isPlatformViewer ? 0 : $viewer['staff_id']);
            return;
        }

        if ($scope === self::SCOPE_PLATFORM) {
            $query->where('owner_type', StaffMusicTrack::OWNER_PLATFORM);
            if (!$isPlatformViewer) {
                $query->where('status', StaffMusicTrack::STATUS_ENABLED);
            }
            return;
        }

        if ($isPlatformViewer) {
            $query->where('owner_type', StaffMusicTrack::OWNER_PLATFORM);
            return;
        }

        $staffId = $viewer['staff_id'];
        $query->where(static function ($q) use ($staffId) {
            $q->where(static function ($platformQuery) {
                $platformQuery->where('owner_type', StaffMusicTrack::OWNER_PLATFORM)
                    ->where('status', StaffMusicTrack::STATUS_ENABLED);
            })->whereOr(static function ($staffQuery) use ($staffId) {
                $staffQuery->where('owner_type', StaffMusicTrack::OWNER_STAFF)
                    ->where('staff_id', $staffId);
            });
        });
    }

    /**
     * @notes 状态过滤（未传或空串时不过滤）
     */
    private static function applyStatus($query, array $filters): void
    {
        if (!array_key_exists('status', $filters)) {
            return;
        }
        $status = $filters['status'];
        if ($status === '' || $status === null || !in_array((string)$status, ['0', '1'], true)) {
            return;
        }
        $query->where('status', (int)$status);
    }

    /**
     * @notes 关键词模糊匹配
     */
    private static function applyKeyword($query, array $filters, array $fields): void
    {
        $keyword = trim((string)($filters['keyword'] ?? ''));
        if ($keyword === '') {
            return;
        }
        $like = '%' . $keyword . '%';
        $query->where(static function ($q) use ($fields, $like) {
            foreach ($fields as $index => $field) {
                if ($index === 0) {
                    $q->whereLike($field, $like);
                } else {
                    $q->whereOr($field, 'like', $like);
                }
            }
        });
    }

    /**
     * @notes 判断当前视角能否编辑该记录
     */
    private static function canEdit(array $viewer, array $item): bool
    {
        if ($viewer['owner_type'] === StaffMusicTrack::OWNER_PLATFORM) {
            return $item['owner_type'] === StaffMusicTrack::OWNER_PLATFORM;
        }
        return $item['owner_type'] === StaffMusicTrack::OWNER_STAFF
            && (int)$item['staff_id'] === $viewer['staff_id'];
    }

    /**
     * @notes 查询记录并校验归属权（越权抛异常）
     */
    private static function findOwnedRow(string $modelClass, int $id, string $ownerType, int $staffId): array
    {
        if ($id <= 0) {
            throw new \RuntimeException('参数错误');
        }
        $row = $modelClass::where('id', $id)->find();
        if (!$row) {
            throw new \RuntimeException('母版不存在或已删除');
        }
        $data = $row->toArray();
        if ((string)$data['owner_type'] !== $ownerType || (int)$data['staff_id'] !== $staffId) {
            throw new \RuntimeException('无权操作该母版');
        }
        return $data;
    }

    /**
     * @notes 查询记录并校验可见范围（平台公共或本人私有）
     */
    private static function findVisibleRow(string $modelClass, int $id, int $staffId): array
    {
        if ($id <= 0) {
            throw new \RuntimeException('参数错误');
        }
        $row = $modelClass::where('id', $id)->find();
        if (!$row) {
            throw new \RuntimeException('母版不存在或已删除');
        }
        $data = $row->toArray();
        $isPlatform = (string)$data['owner_type'] === StaffMusicTrack::OWNER_PLATFORM;
        $isMine = (string)$data['owner_type'] === StaffMusicTrack::OWNER_STAFF && (int)$data['staff_id'] === $staffId;
        if (!$isPlatform && !$isMine) {
            throw new \RuntimeException('无权访问该母版');
        }
        if ($isPlatform && (int)$data['status'] !== StaffMusicTrack::STATUS_ENABLED) {
            throw new \RuntimeException('该公共母版已停用');
        }
        return $data;
    }

    /**
     * @notes 归属上下文归一化
     * @return array{0:string,1:int}
     */
    private static function normalizeOwnerContext(string $ownerType, int $staffId): array
    {
        $ownerType = self::normalizeOwnerType($ownerType);
        if ($ownerType === StaffMusicTrack::OWNER_STAFF) {
            if ($staffId <= 0) {
                throw new \RuntimeException('未绑定服务人员档案');
            }
            return [StaffMusicTrack::OWNER_STAFF, $staffId];
        }
        return [StaffMusicTrack::OWNER_PLATFORM, 0];
    }

    private static function normalizeOwnerType(string $ownerType): string
    {
        return $ownerType === StaffMusicTrack::OWNER_PLATFORM
            ? StaffMusicTrack::OWNER_PLATFORM
            : StaffMusicTrack::OWNER_STAFF;
    }

    /**
     * @notes 视角归一化：平台管理员不读取任何服务人员私有数据
     * @return array{owner_type:string,staff_id:int}
     */
    private static function normalizeViewer(string $viewerOwnerType, int $viewerStaffId): array
    {
        if ($viewerOwnerType === StaffMusicTrack::OWNER_PLATFORM) {
            return ['owner_type' => StaffMusicTrack::OWNER_PLATFORM, 'staff_id' => 0];
        }
        return ['owner_type' => StaffMusicTrack::OWNER_STAFF, 'staff_id' => max(0, $viewerStaffId)];
    }

    private static function normalizeStatus($status): int
    {
        return (int)$status === StaffMusicTrack::STATUS_DISABLED
            ? StaffMusicTrack::STATUS_DISABLED
            : StaffMusicTrack::STATUS_ENABLED;
    }

    private static function normalizeFileUrl($url): string
    {
        $url = trim((string)$url);
        return $url === '' ? '' : FileService::setFileUrl($url);
    }

    /**
     * @notes 统一 JSON 编码（数组/对象/JSON 字符串）
     */
    private static function encodeJson($value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = $decoded === null ? $value : $decoded;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
        return $encoded === false ? '' : $encoded;
    }

    private static function copyTitle(string $title): string
    {
        $title = trim($title);
        return ($title === '' ? '未命名母版' : $title) . '（我的副本）';
    }

    // ------------------------------------------------------------------
    // 平台内置预设数据
    // ------------------------------------------------------------------

    /**
     * @notes 4 条内置仪式环节积木（覆盖 act1~act4）
     */
    private static function defaultBlocks(): array
    {
        return [
            [
                'act_code' => 'act1',
                'block_title' => '新郎登场',
                'action_prompt' => '新郎从舞台侧翼稳步走向主舞台中央，停步面向宾客',
                'mc_design_tpl' => '此刻，请把目光交给今晚最坚定的男人——{groom_name}。他正走向的，是{bride_name}的余生。',
                'mood_image_url' => '',
                'default_track_id' => 0,
                'candidate_track_ids_json' => '',
                'director_cue_json' => self::encodeJson([
                    'standby_tip' => '主持人报幕后 3 秒推门',
                    'light_tip' => '追光锁定新郎',
                    'mic_tip' => '手持麦 2 号提前开启',
                    'prop_tags' => ['手捧花', '胸花'],
                ]),
                'linked_material_keys_json' => self::encodeJson(['bouquet', 'boutonniere']),
                'sort' => 100,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ],
            [
                'act_code' => 'act2',
                'block_title' => '新娘交接',
                'action_prompt' => '新娘由{bride_parents}陪伴至交接区，父亲将新娘的手交给新郎',
                'mc_design_tpl' => '{bride_name}的手，从{bride_parents}的掌心，交到{groom_name}的手中。这是一场关于信任的交接。',
                'mood_image_url' => '',
                'default_track_id' => 0,
                'candidate_track_ids_json' => '',
                'director_cue_json' => self::encodeJson([
                    'standby_tip' => '交接区提前清场',
                    'light_tip' => '双追光汇合',
                    'mic_tip' => '领夹麦与手持麦同时在线',
                    'prop_tags' => ['头纱', '手捧花'],
                ]),
                'linked_material_keys_json' => self::encodeJson(['veil', 'bouquet']),
                'sort' => 90,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ],
            [
                'act_code' => 'act3',
                'block_title' => '誓言交换信物',
                'action_prompt' => '新人相对而立，交换誓言卡后互戴戒指',
                'mc_design_tpl' => '{groom_name}与{bride_name}，请把想对彼此说的话，说给在场所有爱你们的人听。',
                'mood_image_url' => '',
                'default_track_id' => 0,
                'candidate_track_ids_json' => '',
                'director_cue_json' => self::encodeJson([
                    'standby_tip' => '戒指与誓言卡提前上台',
                    'light_tip' => '暖场面光收至 60%',
                    'mic_tip' => '双麦静音，仅留环境声',
                    'prop_tags' => ['戒指', '誓言卡'],
                ]),
                'linked_material_keys_json' => self::encodeJson(['rings', 'vow_cards']),
                'sort' => 80,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ],
            [
                'act_code' => 'act4',
                'block_title' => '举杯礼成',
                'action_prompt' => '新人举杯致意，双方父母上台共同举杯',
                'mc_design_tpl' => '让我们共同举杯，祝福{groom_name}与{bride_name}，也感谢{groom_parents}与{bride_parents}的成全。',
                'mood_image_url' => '',
                'default_track_id' => 0,
                'candidate_track_ids_json' => '',
                'director_cue_json' => self::encodeJson([
                    'standby_tip' => '礼仪小姐提前斟满香槟塔',
                    'light_tip' => '全场面光升至 100%',
                    'mic_tip' => '主持人手持麦切主输出',
                    'prop_tags' => ['交杯酒杯', '香槟塔'],
                ]),
                'linked_material_keys_json' => self::encodeJson(['toast_glasses', 'rings']),
                'sort' => 70,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ],
        ];
    }

    /**
     * @notes 2 套整场仪式组合母版
     */
    private static function defaultFlows(): array
    {
        return [
            [
                'tpl_name' => '暗场浪漫仪式标准版',
                'style_tag' => '暗场浪漫',
                'acts_schema_json' => self::encodeJson([
                    [
                        'act_code' => 'act1',
                        'act_title' => '第一幕 光启·新郎登场',
                        'block_titles' => ['新郎登场'],
                        'music_hint' => '暗场弦乐铺底，追光起',
                    ],
                    [
                        'act_code' => 'act2',
                        'act_title' => '第二幕 交接·两代人的托付',
                        'block_titles' => ['新娘交接'],
                        'music_hint' => '钢琴单音渐进',
                    ],
                    [
                        'act_code' => 'act3',
                        'act_title' => '第三幕 誓言·信物为证',
                        'block_titles' => ['誓言交换信物'],
                        'music_hint' => '一曲贯通，副歌落在戴戒指瞬间',
                    ],
                    [
                        'act_code' => 'act4',
                        'act_title' => '第四幕 礼成·举杯同庆',
                        'block_titles' => ['举杯礼成'],
                        'music_hint' => '弦乐推向高潮后自然收尾',
                    ],
                ]),
                'is_default' => 1,
                'sort' => 100,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ],
            [
                'tpl_name' => '草坪轻奢仪式标准版',
                'style_tag' => '草坪轻奢',
                'acts_schema_json' => self::encodeJson([
                    [
                        'act_code' => 'act1',
                        'act_title' => '第一幕 入场·自然光下的相遇',
                        'block_titles' => ['新郎登场'],
                        'music_hint' => '轻快原声吉他',
                    ],
                    [
                        'act_code' => 'act2',
                        'act_title' => '第二幕 交接·花亭之约',
                        'block_titles' => ['新娘交接'],
                        'music_hint' => '弦乐四重奏轻编',
                    ],
                    [
                        'act_code' => 'act3',
                        'act_title' => '第三幕 誓言·风中承诺',
                        'block_titles' => ['誓言交换信物'],
                        'music_hint' => '人声哼唱版',
                    ],
                    [
                        'act_code' => 'act4',
                        'act_title' => '第四幕 礼成·草坪祝酒',
                        'block_titles' => ['举杯礼成'],
                        'music_hint' => '轻爵士收尾',
                    ],
                ]),
                'is_default' => 0,
                'sort' => 90,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ],
        ];
    }

    /**
     * @notes 5 个管家全天时间模块 + 1 套备婚物资包 + 5 份致辞范本
     */
    private static function defaultDayPlans(): array
    {
        $modules = [
            [
                'module_key' => 'pickup_home',
                'tpl_name' => '接亲出发与回家',
                'sort' => 100,
                'nodes' => [
                    ['base_time' => '06:30', 'title' => '婚车集合与扎花验收', 'location_name' => '男方家楼下'],
                    ['base_time' => '07:30', 'title' => '接亲车队出发', 'location_name' => '女方家'],
                    ['base_time' => '09:00', 'title' => '接亲返程回男方家', 'location_name' => '男方家'],
                ],
                'tips' => '提前一天与车队队长确认路线与备用停车点',
            ],
            [
                'module_key' => 'first_look',
                'tpl_name' => '初见 / First Look',
                'sort' => 90,
                'nodes' => [
                    ['base_time' => '10:30', 'title' => '新人 First Look 独处时刻', 'location_name' => '酒店花园'],
                ],
                'tips' => '清场 5 分钟，仅留摄影摄像',
            ],
            [
                'module_key' => 'tea_ceremony',
                'tpl_name' => '敬茶改口',
                'sort' => 80,
                'nodes' => [
                    ['base_time' => '11:00', 'title' => '男方家敬茶改口', 'location_name' => '男方家客厅'],
                    ['base_time' => '11:40', 'title' => '女方家敬茶改口', 'location_name' => '女方家客厅'],
                ],
                'tips' => '改口红包提前交由父母保管，敬茶顺序先男后女',
            ],
            [
                'module_key' => 'rehearsal',
                'tpl_name' => '仪式彩排',
                'sort' => 70,
                'nodes' => [
                    ['base_time' => '15:30', 'title' => '全员走位与音乐彩排', 'location_name' => '宴会厅主舞台'],
                ],
                'tips' => '重点核对交接区动线、话筒交接与追光位置',
            ],
            [
                'module_key' => 'banquet',
                'tpl_name' => '婚宴开席',
                'sort' => 60,
                'nodes' => [
                    ['base_time' => '18:08', 'title' => '仪式正式开始', 'location_name' => '宴会厅'],
                    ['base_time' => '19:00', 'title' => '新人换敬酒服逐桌敬酒', 'location_name' => '宴会厅'],
                ],
                'tips' => '敬酒路线提前与酒店确认，避开上菜通道',
            ],
        ];

        $plans = [];
        foreach ($modules as $module) {
            $nodes = [];
            foreach ($module['nodes'] as $index => $node) {
                $nodes[] = [
                    'base_time' => $node['base_time'],
                    'title' => $node['title'],
                    'location_name' => $node['location_name'],
                    'address' => '',
                    'visible_roles' => ['butler', 'director'],
                    'role_tips' => ['butler' => $node['title']],
                    'sort' => (count($module['nodes']) - $index) * 10,
                ];
            }
            $plans[] = [
                'tpl_type' => StaffDayPlanTpl::TYPE_TIMELINE_MODULE,
                'module_key' => $module['module_key'],
                'tpl_name' => $module['tpl_name'],
                'content_json' => self::encodeJson([
                    'nodes' => $nodes,
                    'tips' => $module['tips'],
                ]),
                'sort' => $module['sort'],
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ];
        }

        $plans[] = [
            'tpl_type' => StaffDayPlanTpl::TYPE_MATERIAL_PACK,
            'module_key' => 'custom',
            'tpl_name' => '标准备婚物资包',
            'content_json' => self::encodeJson([
                'items' => [
                    [
                        'item_name' => '真假对戒',
                        'quantity_text' => '1对',
                        'source_party' => 'couple',
                        'category' => '仪式道具',
                        'is_critical_prop' => 1,
                        'remark' => '真戒指由督导点收，假戒指用于彩排',
                    ],
                    [
                        'item_name' => '誓言卡',
                        'quantity_text' => '2张',
                        'source_party' => 'couple',
                        'category' => '仪式道具',
                        'is_critical_prop' => 1,
                        'remark' => '提前核对新人手写内容与姓名',
                    ],
                    [
                        'item_name' => '交杯酒',
                        'quantity_text' => '2杯',
                        'source_party' => 'hotel',
                        'category' => '婚宴用品',
                        'is_critical_prop' => 1,
                        'remark' => '与酒店确认酒水与杯具数量',
                    ],
                    [
                        'item_name' => '主改口红包',
                        'quantity_text' => '4个',
                        'source_party' => 'couple',
                        'category' => '敬茶用品',
                        'is_critical_prop' => 1,
                        'remark' => '双方父母各 2 个，提前写好称谓',
                    ],
                    [
                        'item_name' => '手捧花与胸花',
                        'quantity_text' => '各1份',
                        'source_party' => 'team',
                        'category' => '仪式道具',
                        'is_critical_prop' => 0,
                        'remark' => '备一支同款用于抛花环节',
                    ],
                ],
            ]),
            'sort' => 50,
            'status' => StaffMusicTrack::STATUS_ENABLED,
        ];

        $speeches = [
            [
                'role' => 'groom_vow',
                'tpl_name' => '新郎誓言范本',
                'content' => '亲爱的{bride_name}：从今天起，我愿意把每一个平凡的日子都过成我们的纪念日。谢谢你选择我，我会用一生兑现今天的承诺。',
            ],
            [
                'role' => 'bride_vow',
                'tpl_name' => '新娘誓言范本',
                'content' => '亲爱的{groom_name}：谢谢你让我相信，被坚定选择是一件很安心的事。往后余生，请多指教。',
            ],
            [
                'role' => 'groom_parent',
                'tpl_name' => '新郎父母致辞范本',
                'content' => '感谢各位亲友见证{groom_name}与{bride_name}的婚礼。作为父母，我们把最深的祝福送给你们，愿你们相敬相爱、白头偕老。',
            ],
            [
                'role' => 'bride_parent',
                'tpl_name' => '新娘父母致辞范本',
                'content' => '今天把{bride_name}交给{groom_name}，我们很放心。愿你们在往后的日子里彼此体谅、共同成长。',
            ],
            [
                'role' => 'witness',
                'tpl_name' => '证婚人致辞范本',
                'content' => '各位来宾，今天我很荣幸为{groom_name}与{bride_name}证婚。愿你们以爱为名，以诚相待，携手走过人生的每一段风景。',
            ],
        ];

        foreach ($speeches as $index => $speech) {
            $plans[] = [
                'tpl_type' => StaffDayPlanTpl::TYPE_SPEECH_SAMPLE,
                'module_key' => $speech['role'],
                'tpl_name' => $speech['tpl_name'],
                'content_json' => self::encodeJson([
                    'speech_role' => $speech['role'],
                    'content_text' => $speech['content'],
                    'tips' => ['建议控制在 90 秒内，提前与致辞人核对称谓'],
                ]),
                'sort' => 40 - $index * 5,
                'status' => StaffMusicTrack::STATUS_ENABLED,
            ];
        }

        return $plans;
    }
}
