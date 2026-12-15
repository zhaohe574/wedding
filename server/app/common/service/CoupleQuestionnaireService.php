<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 新人问卷服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\notification\Notification;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\questionnaire\CoupleQuestionBank;
use app\common\model\questionnaire\CoupleQuestionnaire;
use app\common\model\questionnaire\CoupleQuestionnaireAnswer;
use app\common\model\questionnaire\CoupleQuestionnaireTask;
use app\common\model\questionnaire\CoupleQuestionnaireVersion;
use think\facade\Db;
use think\facade\Log;

/**
 * 新人问卷服务
 */
class CoupleQuestionnaireService
{
    private const DEFAULT_TITLE = '新人婚礼资料问卷';
    private const DEFAULT_DESCRIPTION = '请填写有助于仪式策划的信息，服务人员会据此完善婚礼流程与表达。';

    private const QUESTION_TYPES = ['text', 'textarea', 'single', 'multiple', 'rating'];
    private const QUESTION_CATEGORIES = [
        '新人基础信息',
        '职业与性格',
        '恋爱经过',
        '求婚故事',
        '家庭成员',
        '仪式风格',
        '特殊纪念',
        '避讳内容',
        '补充说明',
    ];

    private const SUBMITTABLE_STATUSES = [
        CoupleQuestionnaireTask::STATUS_PENDING,
        CoupleQuestionnaireTask::STATUS_VIEWED,
    ];

    private const USER_VISIBLE_SEND_STATUSES = [
        CoupleQuestionnaireTask::SEND_STATUS_SENT,
        CoupleQuestionnaireTask::SEND_STATUS_FAILED,
    ];

    /**
     * 获取基础题库。
     */
    public static function bankList(array $params = []): array
    {
        $query = CoupleQuestionBank::whereNull('delete_time');
        if (($params['status'] ?? '') !== '') {
            $query->where('status', (int)$params['status']);
        }
        if (!empty($params['category'])) {
            $query->where('category', trim((string)$params['category']));
        }
        $type = trim((string)($params['type'] ?? ''));
        if (in_array($type, self::QUESTION_TYPES, true)) {
            $query->where('type', $type);
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('title|category|placeholder', '%' . $keyword . '%');
        }

        return $query->order('category_sort', 'desc')
            ->order('sort', 'desc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
    }

    /**
     * 保存题库题目。
     */
    public static function saveBankQuestion(array $params): array
    {
        $question = self::normalizeQuestion([
            'bank_id' => (int)($params['id'] ?? 0),
            'category' => (string)($params['category'] ?? ''),
            'type' => (string)($params['type'] ?? 'textarea'),
            'title' => (string)($params['title'] ?? ''),
            'placeholder' => (string)($params['placeholder'] ?? ''),
            'options' => $params['options'] ?? [],
            'required' => (int)($params['required'] ?? 0),
            'sort' => (int)($params['sort'] ?? 0),
        ], false);

        $payload = [
            'category' => $question['category'],
            'category_sort' => (int)($params['category_sort'] ?? 0),
            'type' => $question['type'],
            'title' => $question['title'],
            'placeholder' => $question['placeholder'],
            'options' => self::encodeJsonArray($question['options']),
            'required' => (int)$question['required'],
            'sort' => (int)$question['sort'],
            'status' => (int)($params['status'] ?? CoupleQuestionBank::STATUS_ENABLED),
            'update_time' => time(),
        ];

        $id = (int)($params['id'] ?? 0);
        if ($id > 0) {
            CoupleQuestionBank::where('id', $id)->update($payload);
        } else {
            $payload['create_time'] = time();
            $model = CoupleQuestionBank::create($payload);
            $id = (int)$model->id;
        }

        return ['id' => $id];
    }

    /**
     * 删除题库题目。
     */
    public static function deleteBankQuestion(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        return CoupleQuestionBank::where('id', $id)->update([
            'delete_time' => time(),
            'update_time' => time(),
        ]) > 0;
    }

    /**
     * 获取服务人员问卷配置。
     */
    public static function getStaffConfig(int $staffId): array
    {
        self::expireOverdueTasks();
        $config = self::ensureStaffConfig($staffId);
        $latestVersion = self::getLatestVersion($staffId);

        $data = $config->toArray();
        $autoConfig = self::normalizeAutoPushConfig($data, false);
        $data['auto_push_trigger'] = $autoConfig['auto_push_trigger'];
        $data['auto_push_days'] = $autoConfig['auto_push_days'];
        $data['auto_push_time'] = $autoConfig['auto_push_time'];
        $data['push_schedule_desc'] = self::formatPushScheduleDesc(
            (int)($data['push_mode'] ?? CoupleQuestionnaire::PUSH_MODE_AUTO),
            $autoConfig['auto_push_trigger'],
            $autoConfig['auto_push_days'],
            $autoConfig['auto_push_time']
        );
        $data['draft_questions'] = self::normalizeQuestions($data['draft_questions'] ?? []);
        $data['latest_version'] = $latestVersion ? $latestVersion->toArray() : null;
        $data['bank_questions'] = self::bankList(['status' => CoupleQuestionBank::STATUS_ENABLED]);
        $data['categories'] = self::QUESTION_CATEGORIES;
        $data['question_types'] = self::questionTypeOptions();
        $data['staff'] = Db::name('staff')
            ->where('id', $staffId)
            ->whereNull('delete_time')
            ->field('id,sn,name,mobile,status')
            ->find() ?: null;
        $data['pending_task_count'] = CoupleQuestionnaireTask::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->whereIn('status', self::SUBMITTABLE_STATUSES)
            ->count();

        return $data;
    }

    /**
     * 管理员查看全部服务人员问卷配置。
     */
    public static function adminConfigList(array $params = []): array
    {
        self::expireOverdueTasks();
        [$page, $limit] = self::resolvePageParams($params);
        $query = Db::name('staff')
            ->alias('s')
            ->leftJoin('couple_questionnaire q', 'q.staff_id = s.id AND q.delete_time IS NULL')
            ->whereNull('s.delete_time');

        if (!empty($params['staff_id'])) {
            $query->where('s.id', (int)$params['staff_id']);
        }
        if (($params['status'] ?? '') !== '') {
            $status = (int)$params['status'];
            if ($status === CoupleQuestionnaire::STATUS_ENABLED) {
                $query->where(function ($query) {
                    $query->whereNull('q.id')->whereOr('q.status', CoupleQuestionnaire::STATUS_ENABLED);
                });
            } else {
                $query->where('q.status', $status);
            }
        }
        if (($params['push_mode'] ?? '') !== '') {
            $pushMode = (int)$params['push_mode'];
            if ($pushMode === CoupleQuestionnaire::PUSH_MODE_AUTO) {
                $query->where(function ($query) {
                    $query->whereNull('q.id')->whereOr('q.push_mode', CoupleQuestionnaire::PUSH_MODE_AUTO);
                });
            } else {
                $query->where('q.push_mode', $pushMode);
            }
        }
        if (($params['published'] ?? '') !== '') {
            if ((int)$params['published'] === 1) {
                $query->where('q.published_version_no', '>', 0);
            } else {
                $query->where(function ($query) {
                    $query->whereNull('q.id')->whereOr('q.published_version_no', '<=', 0);
                });
            }
        }
        if (!empty($params['keyword'])) {
            $keyword = trim((string)$params['keyword']);
            $query->whereLike('s.name|s.sn|s.mobile|q.title', '%' . $keyword . '%');
        }

        $total = (int)(clone $query)->count('s.id');
        $lists = $query
            ->field('s.id AS staff_id,s.sn AS staff_sn,s.name AS staff_name,s.mobile AS staff_mobile,s.status AS staff_status,'
                . 'q.id AS questionnaire_id,q.title,q.description,q.draft_questions,q.push_mode,q.status AS questionnaire_status,'
                . 'q.auto_push_trigger,q.auto_push_days,q.auto_push_time,'
                . 'q.current_version_id,q.published_version_no,q.published_time,q.update_time')
            ->order('s.id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        $staffIds = array_values(array_filter(array_map(static fn ($item): int => (int)($item['staff_id'] ?? 0), $lists)));
        $pendingCountMap = self::pendingTaskCountMap($staffIds);
        $taskStatsMap = self::staffTaskStatsMap($staffIds);
        foreach ($lists as &$item) {
            $item = self::formatConfigListItem($item);
            $staffId = (int)$item['staff_id'];
            $item['pending_task_count'] = (int)($pendingCountMap[$staffId] ?? 0);
            $item['submitted_task_count'] = (int)($taskStatsMap[$staffId]['submitted_task_count'] ?? 0);
            $item['total_task_count'] = (int)($taskStatsMap[$staffId]['total_task_count'] ?? 0);
        }
        unset($item);

        return [
            'lists' => $lists,
            'total' => $total,
            'count' => $total,
            'page' => $page,
            'limit' => $limit,
            'page_no' => $page,
            'page_size' => $limit,
            'overview' => self::buildAdminOverview(),
        ];
    }

    /**
     * 保存服务人员问卷草稿。
     */
    public static function saveStaffConfig(int $staffId, array $params): bool
    {
        $config = self::ensureStaffConfig($staffId);
        $questions = self::normalizeQuestions($params['questions'] ?? []);
        $autoConfig = self::normalizeAutoPushConfig($params, true);

        $config->save([
            'title' => self::limitText((string)($params['title'] ?? self::DEFAULT_TITLE), 120),
            'description' => self::limitText((string)($params['description'] ?? self::DEFAULT_DESCRIPTION), 500),
            'push_mode' => (int)($params['push_mode'] ?? CoupleQuestionnaire::PUSH_MODE_AUTO) === CoupleQuestionnaire::PUSH_MODE_MANUAL
                ? CoupleQuestionnaire::PUSH_MODE_MANUAL
                : CoupleQuestionnaire::PUSH_MODE_AUTO,
            'auto_push_trigger' => $autoConfig['auto_push_trigger'],
            'auto_push_days' => $autoConfig['auto_push_days'],
            'auto_push_time' => $autoConfig['auto_push_time'],
            'status' => (int)($params['status'] ?? CoupleQuestionnaire::STATUS_ENABLED) === CoupleQuestionnaire::STATUS_DISABLED
                ? CoupleQuestionnaire::STATUS_DISABLED
                : CoupleQuestionnaire::STATUS_ENABLED,
            'draft_questions' => $questions,
            'update_time' => time(),
        ]);

        return true;
    }

    /**
     * 发布服务人员问卷新版本。
     */
    public static function publishStaffVersion(int $staffId, array $params): array
    {
        return Db::transaction(function () use ($staffId, $params) {
            self::saveStaffConfig($staffId, $params);
            $config = self::ensureStaffConfig($staffId);
            $questions = self::normalizeQuestions($config->draft_questions);
            if (empty($questions)) {
                throw new \RuntimeException('请至少配置一道问卷题目');
            }

            $versionNo = (int)CoupleQuestionnaireVersion::where('questionnaire_id', (int)$config->id)->max('version_no') + 1;
            $version = CoupleQuestionnaireVersion::create([
                'questionnaire_id' => (int)$config->id,
                'staff_id' => $staffId,
                'version_no' => $versionNo,
                'title' => (string)$config->title,
                'description' => (string)$config->description,
                'questions' => $questions,
                'create_time' => time(),
            ]);

            $config->current_version_id = (int)$version->id;
            $config->published_version_no = $versionNo;
            $config->published_time = time();
            $config->update_time = time();
            $config->save();

            self::refreshPendingTasksForStaff($staffId);

            return ['version_id' => (int)$version->id, 'version_no' => $versionNo];
        });
    }

    /**
     * 获取服务人员问卷任务。
     */
    public static function staffTaskList(int $staffId, array $params = []): array
    {
        self::expireOverdueTasks();
        [$page, $limit] = self::resolvePageParams($params);
        $query = CoupleQuestionnaireTask::where('staff_id', $staffId)->whereNull('delete_time');
        if (($params['status'] ?? '') !== '') {
            $query->where('status', (int)$params['status']);
        }
        if (($params['send_status'] ?? '') !== '') {
            $query->where('send_status', (int)$params['send_status']);
        }
        if (!empty($params['keyword'])) {
            $keyword = trim((string)$params['keyword']);
            $query->where(function ($query) use ($keyword) {
                $query->whereLike('task_sn|title_snapshot', '%' . $keyword . '%');
                if (ctype_digit($keyword)) {
                    $query->whereOr('order_id', (int)$keyword);
                }
                $query->whereOr('order_id', 'in', function ($subQuery) use ($keyword) {
                    $subQuery->name('order')->whereLike('order_sn', '%' . $keyword . '%')->field('id');
                });
                $query->whereOr('user_id', 'in', function ($subQuery) use ($keyword) {
                    $subQuery->name('user')->whereLike('nickname|mobile', '%' . $keyword . '%')->field('id');
                });
            });
        }

        $total = (clone $query)->count();
        $lists = $query->with(['order', 'user'])
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $item = self::formatTask($item);
        }

        return [
            'lists' => $lists,
            'total' => $total,
            'count' => $total,
            'page' => $page,
            'limit' => $limit,
            'page_no' => $page,
            'page_size' => $limit,
        ];
    }

    /**
     * 管理员查看全部问卷任务。
     */
    public static function adminTaskList(array $params = []): array
    {
        self::expireOverdueTasks();
        [$page, $limit] = self::resolvePageParams($params);
        $query = CoupleQuestionnaireTask::whereNull('delete_time');
        if (!empty($params['staff_id'])) {
            $query->where('staff_id', (int)$params['staff_id']);
        }
        if (!empty($params['order_id'])) {
            $query->where('order_id', (int)$params['order_id']);
        }
        if (($params['status'] ?? '') !== '') {
            $query->where('status', (int)$params['status']);
        }
        if (($params['send_status'] ?? '') !== '') {
            $query->where('send_status', (int)$params['send_status']);
        }
        if (!empty($params['keyword'])) {
            $keyword = trim((string)$params['keyword']);
            $query->where(function ($query) use ($keyword) {
                $query->whereLike('task_sn|title_snapshot', '%' . $keyword . '%');
                if (ctype_digit($keyword)) {
                    $query->whereOr('order_id', (int)$keyword);
                }
                $query->whereOr('order_id', 'in', function ($subQuery) use ($keyword) {
                    $subQuery->name('order')->whereLike('order_sn', '%' . $keyword . '%')->field('id');
                });
                $query->whereOr('user_id', 'in', function ($subQuery) use ($keyword) {
                    $subQuery->name('user')->whereLike('nickname|mobile', '%' . $keyword . '%')->field('id');
                });
                $query->whereOr('staff_id', 'in', function ($subQuery) use ($keyword) {
                    $subQuery->name('staff')->whereLike('name|sn', '%' . $keyword . '%')->field('id');
                });
            });
        }

        $total = (int)(clone $query)->count();
        $lists = $query->with(['order', 'user', 'staff'])
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $item = self::formatTask($item);
        }
        unset($item);

        return [
            'lists' => $lists,
            'total' => $total,
            'count' => $total,
            'page' => $page,
            'limit' => $limit,
            'page_no' => $page,
            'page_size' => $limit,
            'overview' => self::buildAdminOverview(),
        ];
    }

    /**
     * 用户端问卷任务列表。
     */
    public static function userTaskList(int $userId, array $params = []): array
    {
        self::expireOverdueTasks();
        [$page, $limit] = self::resolvePageParams($params);
        $accessibleOrderIds = WeddingAccessService::getActiveCoupleOrderIds($userId);
        $query = CoupleQuestionnaireTask::whereNull('delete_time')
            ->whereIn('send_status', self::USER_VISIBLE_SEND_STATUSES)
            ->where(static function ($q) use ($userId, $accessibleOrderIds) {
                $q->where('user_id', $userId);
                if (!empty($accessibleOrderIds)) {
                    $q->whereOr('order_id', 'in', $accessibleOrderIds);
                }
            });
        if (($params['status'] ?? '') !== '') {
            $query->where('status', (int)$params['status']);
        }
        if (!empty($params['order_id'])) {
            $query->where('order_id', (int)$params['order_id']);
        }

        $total = (clone $query)->count();
        $lists = $query->with(['order', 'staff'])
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $item = self::formatTask($item);
        }

        return [
            'lists' => $lists,
            'total' => $total,
            'count' => $total,
            'page' => $page,
            'limit' => $limit,
            'page_no' => $page,
            'page_size' => $limit,
        ];
    }

    /**
     * 用户端问卷详情。
     */
    public static function userTaskDetail(int $taskId, int $userId): array
    {
        self::expireOverdueTasks($taskId);
        $task = CoupleQuestionnaireTask::with(['order', 'staff'])
            ->where('id', $taskId)
            ->whereIn('send_status', self::USER_VISIBLE_SEND_STATUSES)
            ->find();
        if (!$task) {
            return [];
        }
        $access = WeddingAccessService::canAccessOrder($userId, (int)$task->order_id);
        if ((int)$task->user_id !== $userId && (!$access['allowed'] || !$access['can_edit_prep'])) {
            return [];
        }

        if ((int)$task->status === CoupleQuestionnaireTask::STATUS_PENDING) {
            $task->status = CoupleQuestionnaireTask::STATUS_VIEWED;
            $task->viewed_time = (int)($task->viewed_time ?? 0) > 0 ? (int)$task->viewed_time : time();
            $task->update_time = time();
            $task->save();
        }

        $detail = self::buildTaskDetail($task);
        try {
            $detail['split'] = SplitQuestionnaireService::getSplitDetail($taskId, $userId, 0, false);
        } catch (\Throwable $e) {
            $detail['split'] = null;
        }
        return $detail;
    }

    /**
     * 服务人员端问卷详情。
     */
    public static function staffTaskDetail(int $taskId, int $staffId): array
    {
        $task = CoupleQuestionnaireTask::with(['order', 'user'])
            ->where('id', $taskId)
            ->where('staff_id', $staffId)
            ->find();
        if (!$task) {
            return [];
        }

        $detail = self::buildTaskDetail($task);
        try {
            $detail['split'] = SplitQuestionnaireService::getSplitDetail($taskId, 0, $staffId, false);
        } catch (\Throwable $e) {
            $detail['split'] = null;
        }
        return $detail;
    }

    /**
     * 管理员查看问卷任务详情。
     */
    public static function adminTaskDetail(int $taskId): array
    {
        $task = CoupleQuestionnaireTask::with(['order', 'user', 'staff'])
            ->where('id', $taskId)
            ->find();
        if (!$task) {
            return [];
        }

        $detail = self::buildTaskDetail($task);
        try {
            $detail['split'] = SplitQuestionnaireService::getSplitDetail($taskId, 0, 0, true);
        } catch (\Throwable $e) {
            $detail['split'] = null;
        }
        return $detail;
    }

    /**
     * 提交用户问卷。
     */
    public static function submitUserAnswers(int $taskId, int $userId, array $answers): bool
    {
        if ($taskId <= 0 || $userId <= 0) {
            throw new \RuntimeException('问卷参数错误');
        }

        return Db::transaction(function () use ($taskId, $userId, $answers) {
            $task = CoupleQuestionnaireTask::where('id', $taskId)
                ->lock(true)
                ->find();
            if (!$task) {
                throw new \RuntimeException('问卷不存在');
            }
            $access = WeddingAccessService::canAccessOrder($userId, (int)$task->order_id);
            if ((int)$task->user_id !== $userId && (!$access['allowed'] || !$access['can_edit_prep'])) {
                throw new \RuntimeException('无权提交该问卷');
            }

            self::expireTaskIfNeeded($task);

            if (!in_array((int)$task->send_status, [CoupleQuestionnaireTask::SEND_STATUS_SENT, CoupleQuestionnaireTask::SEND_STATUS_FAILED], true)) {
                throw new \RuntimeException('问卷尚未发送，请联系服务人员');
            }
            if ((int)$task->status === CoupleQuestionnaireTask::STATUS_SUBMITTED) {
                return true;
            }
            if (!in_array((int)$task->status, self::SUBMITTABLE_STATUSES, true)) {
                throw new \RuntimeException('问卷已取消或不可填写');
            }

            $questions = self::resolveTaskQuestions($task, true);
            if (empty($questions)) {
                throw new \RuntimeException('问卷版本快照缺失，请联系服务人员重新发送');
            }
            $cleanAnswers = self::normalizeAnswers($questions, $answers);

            $exists = CoupleQuestionnaireAnswer::where('task_id', (int)$task->id)->lock(true)->find();
            if (!$exists) {
                CoupleQuestionnaireAnswer::create([
                    'task_id' => (int)$task->id,
                    'order_id' => (int)$task->order_id,
                    'questionnaire_id' => (int)$task->questionnaire_id,
                    'version_id' => (int)$task->version_id,
                    'version_no' => (int)$task->version_no,
                    'user_id' => $userId,
                    'staff_id' => (int)$task->staff_id,
                    'questions_snapshot' => $questions,
                    'answers' => $cleanAnswers,
                    'create_time' => time(),
                ]);
            }

            $now = time();
            $task->status = CoupleQuestionnaireTask::STATUS_SUBMITTED;
            $task->questions_snapshot = $questions;
            $task->submitted_time = $now;
            $task->submit_time = $now;
            $task->update_time = $now;
            $task->save();

            return true;
        });
    }

    /**
     * 订单首笔支付后生成新人问卷任务。
     */
    public static function createTaskAfterOrderPendingService(int $orderId, bool $allowAutoPush = true): ?CoupleQuestionnaireTask
    {
        try {
            $task = self::createTaskForOrder($orderId, 0, false);

            if (
                $task
                && $allowAutoPush
                && (int)$task->push_mode === CoupleQuestionnaire::PUSH_MODE_AUTO
                && in_array((int)$task->send_status, [CoupleQuestionnaireTask::SEND_STATUS_PENDING, CoupleQuestionnaireTask::SEND_STATUS_FAILED], true)
                && (int)($task->planned_send_time ?? 0) <= time()
            ) {
                self::sendTaskNotice((int)$task->id, false);
            }

            return $task;
        } catch (\Throwable $e) {
            Log::error('新人问卷任务生成失败：' . $e->getMessage());
            return null;
        }
    }

    /**
     * 为指定订单创建或复用新人问卷任务。
     */
    public static function createTaskForOrder(int $orderId, int $staffId = 0, bool $strict = true): ?CoupleQuestionnaireTask
    {
        if ($orderId <= 0) {
            if ($strict) {
                throw new \RuntimeException('请选择订单');
            }
            return null;
        }

        return Db::transaction(function () use ($orderId, $staffId, $strict) {
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                if ($strict) {
                    throw new \RuntimeException('订单不存在');
                }
                return null;
            }
            if ((int)$order->user_id <= 0) {
                if ($strict) {
                    throw new \RuntimeException('订单未绑定客户，无法发送问卷');
                }
                return null;
            }
            if (!in_array((int)$order->order_status, [Order::STATUS_PENDING_SERVICE, Order::STATUS_IN_SERVICE, Order::STATUS_COMPLETED, Order::STATUS_REVIEWED], true)) {
                if ($strict) {
                    throw new \RuntimeException('当前订单状态不可发送问卷');
                }
                return null;
            }

            $exists = CoupleQuestionnaireTask::where('order_id', $orderId)->lock(true)->find();
            if ($exists) {
                if ($staffId > 0 && (int)$exists->staff_id !== $staffId) {
                    throw new \RuntimeException('订单问卷不属于当前服务人员');
                }
                return $exists;
            }

            $mainItem = self::resolveOrderStaffItem($orderId, $staffId);
            $resolvedStaffId = (int)($mainItem['staff_id'] ?? 0);
            if ($resolvedStaffId <= 0) {
                if ($strict) {
                    throw new \RuntimeException('订单未绑定服务人员，无法发送问卷');
                }
                Log::info('新人问卷跳过：订单无主服务人员，order_id=' . $orderId);
                return null;
            }
            if ($staffId > 0 && $resolvedStaffId !== $staffId) {
                throw new \RuntimeException('当前服务人员无权发送该订单问卷');
            }

            $config = CoupleQuestionnaire::where('staff_id', $resolvedStaffId)
                ->where('status', CoupleQuestionnaire::STATUS_ENABLED)
                ->find();
            if (!$config) {
                if ($strict) {
                    throw new \RuntimeException('服务人员未启用问卷配置');
                }
                Log::info('新人问卷跳过：服务人员未配置问卷，staff_id=' . $resolvedStaffId);
                return null;
            }

            $version = self::getLatestVersion($resolvedStaffId);
            $questions = $version ? self::normalizeQuestions($version->questions) : [];
            if (!$version || empty($questions)) {
                if ($strict) {
                    throw new \RuntimeException('服务人员无可用问卷版本，请先发布问卷');
                }
                Log::info('新人问卷跳过：服务人员无可用问卷版本，staff_id=' . $resolvedStaffId);
                return null;
            }

            $now = time();
            $serviceDate = trim((string)($mainItem['service_date'] ?? ($order->service_date ?? '')));
            $trigger = (int)($config->auto_push_trigger ?? CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE);
            $days = (int)($config->auto_push_days ?? 0);
            $pushTime = trim((string)($config->auto_push_time ?? CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME)) ?: CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME;
            $plannedSendTime = self::resolvePlannedSendTime((int)$config->push_mode, $trigger, $days, $pushTime, $serviceDate, $now);

            $task = CoupleQuestionnaireTask::create([
                'task_sn' => CoupleQuestionnaireTask::generateTaskSn(),
                'order_id' => (int)$order->id,
                'order_item_id' => (int)($mainItem['id'] ?? 0),
                'user_id' => (int)$order->user_id,
                'staff_id' => $resolvedStaffId,
                'questionnaire_id' => (int)$config->id,
                'version_id' => (int)$version->id,
                'version_no' => (int)$version->version_no,
                'title_snapshot' => (string)$version->title,
                'description_snapshot' => (string)$version->description,
                'questions_snapshot' => $questions,
                'status' => CoupleQuestionnaireTask::STATUS_PENDING,
                'send_status' => CoupleQuestionnaireTask::SEND_STATUS_PENDING,
                'push_mode' => (int)$config->push_mode,
                'auto_push_trigger' => $trigger,
                'auto_push_days' => $days,
                'auto_push_time' => $pushTime,
                'planned_send_time' => $plannedSendTime,
                'expire_time' => $now + 30 * 86400,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            // 计划推送晚于当前时间时，问卷有效期顺延到计划推送后 30 天。
            if ($plannedSendTime > $now) {
                $task->expire_time = $plannedSendTime + 30 * 86400;
                $task->save();
            }

            return $task;
        });
    }

    /**
     * 订单取消时联动取消尚未提交的问卷任务。
     */
    public static function cancelTasksByOrder(int $orderId, string $reason = ''): int
    {
        if ($orderId <= 0) {
            return 0;
        }

        return (int)CoupleQuestionnaireTask::where('order_id', $orderId)
            ->whereNull('delete_time')
            ->whereIn('status', self::SUBMITTABLE_STATUSES)
            ->update([
                'status' => CoupleQuestionnaireTask::STATUS_CANCELLED,
                'update_time' => time(),
            ]);
    }

    /**
     * 定时扫描并派发到点的自动推送问卷任务。
     */
    public static function dispatchScheduledAutoPushTasks(int $limit = 50): int
    {
        self::expireOverdueTasks();

        $now = time();
        $limit = max(1, $limit);
        $tasks = CoupleQuestionnaireTask::whereNull('delete_time')
            ->where('push_mode', CoupleQuestionnaire::PUSH_MODE_AUTO)
            ->whereIn('status', self::SUBMITTABLE_STATUSES)
            ->where('planned_send_time', '>', 0)
            ->where('planned_send_time', '<=', $now)
            ->where(function ($query) use ($now) {
                $query->where('send_status', CoupleQuestionnaireTask::SEND_STATUS_PENDING)
                    ->whereOr(function ($subQuery) use ($now) {
                        $subQuery->where('send_status', CoupleQuestionnaireTask::SEND_STATUS_FAILED)
                            ->where('send_count', '<', 3)
                            ->where('next_retry_time', '<=', $now);
                    });
            })
            ->order('planned_send_time', 'asc')
            ->limit($limit)
            ->select();

        $handled = 0;
        foreach ($tasks as $task) {
            try {
                $order = Order::where('id', (int)$task->order_id)->find();
                if (
                    !$order
                    || !in_array((int)$order->order_status, [Order::STATUS_PENDING_SERVICE, Order::STATUS_IN_SERVICE, Order::STATUS_COMPLETED, Order::STATUS_REVIEWED], true)
                ) {
                    self::cancelTasksByOrder((int)$task->order_id, '订单状态变更自动关闭');
                    continue;
                }
                if ((int)($order->is_paused ?? 0) === 1) {
                    continue;
                }

                if (self::sendTaskNotice((int)$task->id, false)) {
                    $handled++;
                }
            } catch (\Throwable $e) {
                Log::error('新人问卷定时自动推送失败，task_id=' . (int)$task->id . '，错误：' . $e->getMessage());
            }
        }

        return $handled;
    }

    /**
     * 订单改期后重算「距服务日前 N 天」类任务的计划推送时间。
     */
    public static function syncPlannedSendTimeOnOrderReschedule(int $orderId, string $newServiceDate): int
    {
        if ($orderId <= 0 || trim($newServiceDate) === '') {
            return 0;
        }

        $tasks = CoupleQuestionnaireTask::where('order_id', $orderId)
            ->whereNull('delete_time')
            ->where('push_mode', CoupleQuestionnaire::PUSH_MODE_AUTO)
            ->where('auto_push_trigger', CoupleQuestionnaire::AUTO_PUSH_BEFORE_SERVICE)
            ->where('send_status', CoupleQuestionnaireTask::SEND_STATUS_PENDING)
            ->whereIn('status', self::SUBMITTABLE_STATUSES)
            ->select();

        $updated = 0;
        $now = time();
        foreach ($tasks as $task) {
            $newPlanned = self::resolvePlannedSendTime(
                (int)$task->push_mode,
                (int)$task->auto_push_trigger,
                (int)$task->auto_push_days,
                (string)$task->auto_push_time,
                trim($newServiceDate),
                $now
            );

            $task->planned_send_time = $newPlanned;
            $task->expire_time = ($newPlanned > $now ? $newPlanned : $now) + 30 * 86400;
            $task->update_time = $now;
            $task->save();
            $updated++;

            if ($newPlanned <= $now) {
                try {
                    self::sendTaskNotice((int)$task->id, false);
                } catch (\Throwable $e) {
                    Log::warning('新人问卷改期补偿推送失败，task_id=' . (int)$task->id . '，错误：' . $e->getMessage());
                }
            }
        }

        return $updated;
    }

    /**
     * 手动发送问卷。
     */
    public static function manualSendTask(int $taskId, int $staffId): bool
    {
        if ($taskId <= 0 || $staffId <= 0) {
            throw new \RuntimeException('问卷参数错误');
        }

        $task = CoupleQuestionnaireTask::where('id', $taskId)
            ->where('staff_id', $staffId)
            ->find();
        if (!$task) {
            throw new \RuntimeException('问卷任务不存在');
        }
        self::assertTaskCanBeSent($task);

        if (!self::sendTaskNotice($taskId, true)) {
            throw new \RuntimeException('发送失败，已记录失败原因，可稍后重试');
        }
        return true;
    }

    /**
     * 手动创建/补发指定订单问卷。
     */
    public static function manualSendTaskByOrder(int $orderId, int $staffId): array
    {
        if ($orderId <= 0 || $staffId <= 0) {
            throw new \RuntimeException('请选择订单');
        }

        $task = self::createTaskForOrder($orderId, $staffId, true);
        if (!$task) {
            throw new \RuntimeException('问卷任务创建失败');
        }
        self::assertTaskCanBeSent($task);

        $sent = self::sendTaskNotice((int)$task->id, true);
        if (!$sent) {
            throw new \RuntimeException('发送失败，已记录失败原因，可稍后重试');
        }

        $freshTask = CoupleQuestionnaireTask::with(['order', 'user'])->find((int)$task->id);
        if (!$freshTask) {
            throw new \RuntimeException('问卷任务不存在');
        }
        return self::buildTaskDetail($freshTask);
    }

    /**
     * 管理员手动发送问卷。
     */
    public static function adminSendTask(int $taskId): bool
    {
        if ($taskId <= 0) {
            throw new \RuntimeException('问卷参数错误');
        }

        $task = CoupleQuestionnaireTask::where('id', $taskId)->find();
        if (!$task) {
            throw new \RuntimeException('问卷任务不存在');
        }
        self::assertTaskCanBeSent($task);

        if (!self::sendTaskNotice($taskId, true)) {
            throw new \RuntimeException('发送失败，已记录失败原因，可稍后重试');
        }
        return true;
    }

    /**
     * 管理员手动创建/补发指定订单问卷。
     */
    public static function adminSendTaskByOrder(int $orderId): array
    {
        if ($orderId <= 0) {
            throw new \RuntimeException('请选择订单');
        }

        $task = self::createTaskForOrder($orderId, 0, true);
        if (!$task) {
            throw new \RuntimeException('问卷任务创建失败');
        }
        self::assertTaskCanBeSent($task);

        $sent = self::sendTaskNotice((int)$task->id, true);
        if (!$sent) {
            throw new \RuntimeException('发送失败，已记录失败原因，可稍后重试');
        }

        $freshTask = CoupleQuestionnaireTask::with(['order', 'user', 'staff'])->find((int)$task->id);
        if (!$freshTask) {
            throw new \RuntimeException('问卷任务不存在');
        }
        return self::buildTaskDetail($freshTask);
    }

    /**
     * 发送任务通知。
     */
    public static function sendTaskNotice(int $taskId, bool $force = false): bool
    {
        $task = Db::transaction(function () use ($taskId, $force) {
            $task = CoupleQuestionnaireTask::where('id', $taskId)->lock(true)->find();
            if (!$task) {
                return null;
            }

            self::expireTaskIfNeeded($task);
            if (!in_array((int)$task->status, self::SUBMITTABLE_STATUSES, true)) {
                return null;
            }
            if (!$force && (int)$task->send_status === CoupleQuestionnaireTask::SEND_STATUS_SENT) {
                return $task;
            }
            if ((int)$task->user_id <= 0) {
                self::markTaskSendFailed($task, '订单未绑定客户');
                return null;
            }
            if (empty(self::resolveTaskQuestions($task, true))) {
                self::markTaskSendFailed($task, '问卷版本快照缺失');
                return null;
            }

            $task->send_status = CoupleQuestionnaireTask::SEND_STATUS_SENDING;
            $task->last_send_time = time();
            $task->send_count = (int)$task->send_count + 1;
            $task->send_error = '';
            $task->next_retry_time = 0;
            $task->update_time = time();
            $task->save();

            return $task;
        });

        if (!$task) {
            return false;
        }

        $task = CoupleQuestionnaireTask::with(['order', 'staff'])->find((int)$task->id);
        if (!$task) {
            return false;
        }

        $orderSn = (string)($task->order->order_sn ?? '');
        $staffName = (string)($task->staff->name ?? '服务人员');
        $title = '请填写新人问卷';
        $content = sprintf('订单%s的婚礼仪式资料问卷已准备好，请补充新人信息，方便%s完善仪式策划。', $orderSn, $staffName);

        $success = StationNotificationService::sendUnique((int)$task->user_id,
                Notification::TYPE_ORDER,
                $title,
                $content,
                StationNotificationService::TARGET_COUPLE_QUESTIONNAIRE,
                (int)$task->id,
                0,
                ['event' => 'sendTaskNotice', 'instance' => json_encode([(int)$task->id, (int)$task->send_count, $force])]);

        $now = time();
        if ($success) {
            CoupleQuestionnaireTask::where('id', (int)$task->id)->update([
                'send_status' => CoupleQuestionnaireTask::SEND_STATUS_SENT,
                'send_time' => (int)($task->send_time ?? 0) > 0 ? (int)$task->send_time : $now,
                'last_send_time' => $now,
                'send_error' => '',
                'next_retry_time' => 0,
                'update_time' => $now,
            ]);
            return true;
        }

        CoupleQuestionnaireTask::where('id', (int)$task->id)->update([
            'send_status' => CoupleQuestionnaireTask::SEND_STATUS_FAILED,
            'send_error' => '站内消息写入失败',
            'next_retry_time' => $now + 300,
            'last_send_time' => $now,
            'update_time' => $now,
        ]);
        return false;
    }

    /**
     * 归一化自动推送时间条件，严格模式下对自动推送必填项做校验。
     */
    private static function normalizeAutoPushConfig(array $params, bool $strict = true): array
    {
        $pushMode = (int)($params['push_mode'] ?? CoupleQuestionnaire::PUSH_MODE_AUTO) === CoupleQuestionnaire::PUSH_MODE_MANUAL
            ? CoupleQuestionnaire::PUSH_MODE_MANUAL
            : CoupleQuestionnaire::PUSH_MODE_AUTO;
        $trigger = (int)($params['auto_push_trigger'] ?? CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE);
        if (!in_array($trigger, [
            CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE,
            CoupleQuestionnaire::AUTO_PUSH_BEFORE_SERVICE,
            CoupleQuestionnaire::AUTO_PUSH_AFTER_PAID,
        ], true)) {
            $trigger = CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE;
        }
        $days = (int)($params['auto_push_days'] ?? 0);
        $pushTime = trim((string)($params['auto_push_time'] ?? CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME));
        $timePattern = '/^([01]\d|2[0-3]):[0-5]\d$/';
        $strictAuto = $strict && $pushMode === CoupleQuestionnaire::PUSH_MODE_AUTO;

        if ($trigger === CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE) {
            $days = 0;
            $pushTime = CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME;
        } elseif ($trigger === CoupleQuestionnaire::AUTO_PUSH_BEFORE_SERVICE) {
            if ($strictAuto) {
                if ($days < 1 || $days > 365) {
                    throw new \RuntimeException('请设置距服务日前推送天数（1-365天）');
                }
                if (!preg_match($timePattern, $pushTime)) {
                    throw new \RuntimeException('自动推送时间格式应为 HH:MM');
                }
            } else {
                $days = $days > 0 ? min(365, $days) : 15;
                if (!preg_match($timePattern, $pushTime)) {
                    $pushTime = CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME;
                }
            }
        } elseif ($trigger === CoupleQuestionnaire::AUTO_PUSH_AFTER_PAID) {
            if ($strictAuto) {
                if ($days < 1 || $days > 90) {
                    throw new \RuntimeException('请设置支付后延迟推送天数（1-90天）');
                }
                if (!preg_match($timePattern, $pushTime)) {
                    throw new \RuntimeException('自动推送时间格式应为 HH:MM');
                }
            } else {
                $days = $days > 0 ? min(90, $days) : 3;
                if (!preg_match($timePattern, $pushTime)) {
                    $pushTime = CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME;
                }
            }
        }

        return [
            'auto_push_trigger' => $trigger,
            'auto_push_days' => $days,
            'auto_push_time' => $pushTime,
        ];
    }

    /**
     * 生成自动推送时间条件文案。
     */
    private static function formatPushScheduleDesc(int $pushMode, int $trigger, int $days, string $pushTime): string
    {
        if ($pushMode === CoupleQuestionnaire::PUSH_MODE_MANUAL) {
            return '手动触发';
        }
        if ($trigger === CoupleQuestionnaire::AUTO_PUSH_BEFORE_SERVICE) {
            return "距服务日前 {$days} 天 {$pushTime}";
        }
        if ($trigger === CoupleQuestionnaire::AUTO_PUSH_AFTER_PAID) {
            return "支付后 {$days} 天 {$pushTime}";
        }
        return '支付后立即推送';
    }

    /**
     * 计算任务计划自动推送时间戳（0 表示立即或手动）。
     */
    public static function resolvePlannedSendTime(int $pushMode, int $trigger, int $days, string $pushTime, string $serviceDate, int $baseTime): int
    {
        if ($pushMode !== CoupleQuestionnaire::PUSH_MODE_AUTO || $trigger === CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE) {
            return 0;
        }

        $timePart = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $pushTime) ? $pushTime : CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME;

        if ($trigger === CoupleQuestionnaire::AUTO_PUSH_BEFORE_SERVICE) {
            $serviceDate = trim($serviceDate);
            if ($serviceDate === '' || ($serviceTs = strtotime($serviceDate)) === false) {
                return 0;
            }
            $targetDate = date('Y-m-d', strtotime("-{$days} days", $serviceTs));
            $planned = (int)strtotime($targetDate . ' ' . $timePart . ':00');
            return $planned <= $baseTime ? $baseTime : $planned;
        }

        if ($trigger === CoupleQuestionnaire::AUTO_PUSH_AFTER_PAID) {
            $targetDate = date('Y-m-d', strtotime("+{$days} days", $baseTime));
            $planned = (int)strtotime($targetDate . ' ' . $timePart . ':00');
            return $planned <= $baseTime ? $baseTime : $planned;
        }

        return 0;
    }

    private static function ensureStaffConfig(int $staffId): CoupleQuestionnaire
    {
        $config = CoupleQuestionnaire::where('staff_id', $staffId)->find();
        if ($config) {
            return $config;
        }

        return CoupleQuestionnaire::create([
            'staff_id' => $staffId,
            'title' => self::DEFAULT_TITLE,
            'description' => self::DEFAULT_DESCRIPTION,
            'push_mode' => CoupleQuestionnaire::PUSH_MODE_AUTO,
            'auto_push_trigger' => CoupleQuestionnaire::AUTO_PUSH_IMMEDIATE,
            'auto_push_days' => 0,
            'auto_push_time' => CoupleQuestionnaire::DEFAULT_AUTO_PUSH_TIME,
            'status' => CoupleQuestionnaire::STATUS_ENABLED,
            'draft_questions' => self::defaultQuestionsFromBank(),
            'current_version_id' => 0,
            'create_time' => time(),
            'update_time' => time(),
        ]);
    }

    private static function getLatestVersion(int $staffId): ?CoupleQuestionnaireVersion
    {
        return CoupleQuestionnaireVersion::where('staff_id', $staffId)
            ->order('id', 'desc')
            ->find();
    }

    private static function refreshPendingTasksForStaff(int $staffId): void
    {
        // 已创建任务必须保持创建时的问卷版本快照；发布新版仅影响后续新任务。
    }

    private static function resolveOrderStaffItem(int $orderId, int $staffId = 0): array
    {
        if ($orderId <= 0) {
            return [];
        }

        $query = OrderItem::where('order_id', $orderId)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED);
        if ($staffId > 0) {
            $query->where('staff_id', $staffId);
        } else {
            $query->where('item_type', OrderItem::TYPE_SERVICE);
        }

        $item = $query->order('id', 'asc')->find();
        if (!$item && $staffId <= 0) {
            $item = OrderItem::where('order_id', $orderId)
                ->where('staff_id', '>', 0)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->order('id', 'asc')
                ->find();
        }

        return $item ? $item->toArray() : [];
    }

    private static function assertTaskCanBeSent(CoupleQuestionnaireTask $task): void
    {
        self::expireTaskIfNeeded($task);
        if (!in_array((int)$task->status, self::SUBMITTABLE_STATUSES, true)) {
            throw new \RuntimeException('当前问卷已提交、已取消或已过期，无法发送');
        }
        if ((int)$task->user_id <= 0 || (int)$task->order_id <= 0) {
            throw new \RuntimeException('问卷缺少订单或客户绑定');
        }
        if (empty(self::resolveTaskQuestions($task, true))) {
            throw new \RuntimeException('问卷版本快照缺失，请取消后重新创建任务');
        }
    }

    private static function markTaskSendFailed(CoupleQuestionnaireTask $task, string $message): void
    {
        $now = time();
        $task->send_status = CoupleQuestionnaireTask::SEND_STATUS_FAILED;
        $task->send_error = self::limitText($message, 500);
        $task->next_retry_time = $now + 300;
        $task->last_send_time = $now;
        $task->update_time = $now;
        $task->save();
    }

    private static function expireOverdueTasks(int $taskId = 0): void
    {
        $query = CoupleQuestionnaireTask::whereIn('status', self::SUBMITTABLE_STATUSES)
            ->where('expire_time', '>', 0)
            ->where('expire_time', '<=', time());
        if ($taskId > 0) {
            $query->where('id', $taskId);
        }
        $query->update([
            'status' => CoupleQuestionnaireTask::STATUS_EXPIRED,
            'update_time' => time(),
        ]);
    }

    private static function expireTaskIfNeeded(CoupleQuestionnaireTask $task): void
    {
        if (
            in_array((int)$task->status, self::SUBMITTABLE_STATUSES, true)
            && (int)($task->expire_time ?? 0) > 0
            && (int)$task->expire_time <= time()
        ) {
            $task->status = CoupleQuestionnaireTask::STATUS_EXPIRED;
            $task->update_time = time();
            $task->save();
        }
    }

    private static function buildTaskDetail(CoupleQuestionnaireTask $task): array
    {
        $data = self::formatTask($task->toArray());
        $data['questions'] = self::resolveTaskQuestions($task, true);
        $answer = CoupleQuestionnaireAnswer::where('task_id', (int)$task->id)
            ->order('id', 'desc')
            ->find();
        $data['answer'] = $answer ? $answer->toArray() : null;
        return $data;
    }

    private static function formatTask(array $item): array
    {
        $status = (int)($item['status'] ?? CoupleQuestionnaireTask::STATUS_PENDING);
        $sendStatus = (int)($item['send_status'] ?? CoupleQuestionnaireTask::SEND_STATUS_PENDING);
        $item['status_desc'] = match ($status) {
            CoupleQuestionnaireTask::STATUS_SUBMITTED => '已填写',
            CoupleQuestionnaireTask::STATUS_CANCELLED => '已取消',
            CoupleQuestionnaireTask::STATUS_VIEWED => '已查看',
            CoupleQuestionnaireTask::STATUS_EXPIRED => '已过期',
            default => '待填写',
        };
        $item['send_status_desc'] = match ($sendStatus) {
            CoupleQuestionnaireTask::SEND_STATUS_SENT => '已推送',
            CoupleQuestionnaireTask::SEND_STATUS_FAILED => '推送失败',
            CoupleQuestionnaireTask::SEND_STATUS_SENDING => '推送中',
            default => '待推送',
        };
        $item['can_submit'] = in_array($status, self::SUBMITTABLE_STATUSES, true) && in_array($sendStatus, self::USER_VISIBLE_SEND_STATUSES, true) ? 1 : 0;
        $item['can_resend'] = in_array($status, self::SUBMITTABLE_STATUSES, true) ? 1 : 0;
        foreach (['send_time', 'last_send_time', 'viewed_time', 'expire_time', 'submit_time', 'submitted_time', 'next_retry_time', 'planned_send_time'] as $field) {
            if (array_key_exists($field, $item)) {
                $item[$field] = self::formatTimeValue($item[$field]);
            }
        }
        if (empty($item['staff_name']) && !empty($item['staff']['name'])) {
            $item['staff_name'] = (string)$item['staff']['name'];
        }
        $item['send_error'] = (string)($item['send_error'] ?? '');
        $item['push_mode_desc'] = (int)($item['push_mode'] ?? CoupleQuestionnaire::PUSH_MODE_AUTO) === CoupleQuestionnaire::PUSH_MODE_MANUAL
            ? '手动触发'
            : '自动推送';
        $autoConfig = self::normalizeAutoPushConfig($item, false);
        $item['auto_push_trigger'] = $autoConfig['auto_push_trigger'];
        $item['auto_push_days'] = $autoConfig['auto_push_days'];
        $item['auto_push_time'] = $autoConfig['auto_push_time'];
        $item['push_schedule_desc'] = self::formatPushScheduleDesc(
            (int)($item['push_mode'] ?? CoupleQuestionnaire::PUSH_MODE_AUTO),
            $autoConfig['auto_push_trigger'],
            $autoConfig['auto_push_days'],
            $autoConfig['auto_push_time']
        );
        return $item;
    }

    private static function resolveTaskQuestions(CoupleQuestionnaireTask $task, bool $allowVersionFallback = true): array
    {
        if (!empty($task->questions_snapshot)) {
            return self::normalizeQuestions($task->questions_snapshot);
        }

        if (!$allowVersionFallback || (int)$task->version_id <= 0) {
            return [];
        }

        $version = CoupleQuestionnaireVersion::where('id', (int)$task->version_id)->find();
        $questions = $version ? self::normalizeQuestions($version->questions) : [];
        if (!empty($questions) && in_array((int)$task->status, self::SUBMITTABLE_STATUSES, true)) {
            $task->questions_snapshot = $questions;
            $task->title_snapshot = trim((string)$task->title_snapshot) !== '' ? (string)$task->title_snapshot : (string)$version->title;
            $task->description_snapshot = trim((string)$task->description_snapshot) !== '' ? (string)$task->description_snapshot : (string)$version->description;
            $task->update_time = time();
            $task->save();
        }

        return $questions;
    }

    private static function resolvePageParams(array $params): array
    {
        $page = (int)($params['page'] ?? $params['page_no'] ?? 1);
        $limit = (int)($params['limit'] ?? $params['page_size'] ?? $params['size'] ?? 10);
        return [max($page, 1), min(max($limit, 1), 50)];
    }

    private static function pendingTaskCountMap(array $staffIds): array
    {
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        if (empty($staffIds)) {
            return [];
        }

        $rows = Db::name('couple_questionnaire_task')
            ->whereIn('staff_id', $staffIds)
            ->whereIn('status', self::SUBMITTABLE_STATUSES)
            ->whereNull('delete_time')
            ->field('staff_id, COUNT(*) AS pending_count')
            ->group('staff_id')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['staff_id']] = (int)$row['pending_count'];
        }
        return $map;
    }

    /**
     * 批量统计服务人员的问卷任务数量（待填写/已提交/全部）。
     */
    private static function staffTaskStatsMap(array $staffIds): array
    {
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        if (empty($staffIds)) {
            return [];
        }

        $submittableStatuses = implode(',', array_map('intval', self::SUBMITTABLE_STATUSES));
        $rows = Db::name('couple_questionnaire_task')
            ->whereIn('staff_id', $staffIds)
            ->whereNull('delete_time')
            ->field('staff_id, COUNT(*) AS total_task_count,'
                . ' SUM(CASE WHEN status IN (' . $submittableStatuses . ') THEN 1 ELSE 0 END) AS pending_task_count,'
                . ' SUM(CASE WHEN status = ' . (int)CoupleQuestionnaireTask::STATUS_SUBMITTED . ' THEN 1 ELSE 0 END) AS submitted_task_count')
            ->group('staff_id')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['staff_id']] = [
                'pending_task_count' => (int)($row['pending_task_count'] ?? 0),
                'submitted_task_count' => (int)($row['submitted_task_count'] ?? 0),
                'total_task_count' => (int)($row['total_task_count'] ?? 0),
            ];
        }
        return $map;
    }

    private static function formatConfigListItem(array $item): array
    {
        $questionnaireId = (int)($item['questionnaire_id'] ?? 0);
        $draftQuestions = $item['draft_questions'] ?? [];
        if (is_string($draftQuestions)) {
            $decodedQuestions = json_decode($draftQuestions, true);
            $draftQuestions = is_array($decodedQuestions) ? $decodedQuestions : [];
        }
        if (!is_array($draftQuestions)) {
            $draftQuestions = [];
        }
        $pushMode = $questionnaireId > 0
            ? (int)($item['push_mode'] ?? CoupleQuestionnaire::PUSH_MODE_AUTO)
            : CoupleQuestionnaire::PUSH_MODE_AUTO;
        $status = $questionnaireId > 0
            ? (int)($item['questionnaire_status'] ?? CoupleQuestionnaire::STATUS_ENABLED)
            : CoupleQuestionnaire::STATUS_ENABLED;
        $versionNo = (int)($item['published_version_no'] ?? 0);

        $item['questionnaire_id'] = $questionnaireId;
        $item['has_config'] = $questionnaireId > 0;
        $item['draft_question_count'] = count($draftQuestions);
        unset($item['draft_questions']);
        $item['title'] = trim((string)($item['title'] ?? '')) ?: self::DEFAULT_TITLE;
        $item['description'] = trim((string)($item['description'] ?? '')) ?: self::DEFAULT_DESCRIPTION;
        $item['push_mode'] = $pushMode;
        $item['push_mode_desc'] = $pushMode === CoupleQuestionnaire::PUSH_MODE_MANUAL ? '手动触发' : '自动推送';
        $autoConfig = self::normalizeAutoPushConfig($item, false);
        $item['auto_push_trigger'] = $autoConfig['auto_push_trigger'];
        $item['auto_push_days'] = $autoConfig['auto_push_days'];
        $item['auto_push_time'] = $autoConfig['auto_push_time'];
        $item['push_schedule_desc'] = self::formatPushScheduleDesc(
            $pushMode,
            $autoConfig['auto_push_trigger'],
            $autoConfig['auto_push_days'],
            $autoConfig['auto_push_time']
        );
        $item['status'] = $status;
        $item['status_desc'] = $status === CoupleQuestionnaire::STATUS_ENABLED ? '启用' : '停用';
        $item['published'] = $versionNo > 0;
        $item['published_version_no'] = $versionNo;
        $item['published_time'] = self::formatTimeValue($item['published_time'] ?? 0);
        $item['update_time'] = self::formatTimeValue($item['update_time'] ?? 0);
        $item['staff'] = [
            'id' => (int)($item['staff_id'] ?? 0),
            'sn' => (string)($item['staff_sn'] ?? ''),
            'name' => (string)($item['staff_name'] ?? ''),
            'mobile' => (string)($item['staff_mobile'] ?? ''),
            'status' => (int)($item['staff_status'] ?? 0),
        ];
        return $item;
    }

    /**
     * 管理端问卷 Hub 聚合统计。
     */
    private static function buildAdminOverview(): array
    {
        $staffTotal = (int)Db::name('staff')->whereNull('delete_time')->count();

        $configuredRow = Db::name('couple_questionnaire')
            ->alias('q')
            ->join('staff s', 's.id = q.staff_id AND s.delete_time IS NULL')
            ->whereNull('q.delete_time')
            ->field('COUNT(DISTINCT q.staff_id) AS configured_count')
            ->find();
        $configuredCount = (int)($configuredRow['configured_count'] ?? 0);

        $publishedRow = Db::name('couple_questionnaire')
            ->alias('q')
            ->join('staff s', 's.id = q.staff_id AND s.delete_time IS NULL')
            ->whereNull('q.delete_time')
            ->where('q.published_version_no', '>', 0)
            ->field('COUNT(DISTINCT q.staff_id) AS published_count')
            ->find();
        $publishedCount = (int)($publishedRow['published_count'] ?? 0);

        $submittableStatuses = implode(',', array_map('intval', self::SUBMITTABLE_STATUSES));
        $taskRow = Db::name('couple_questionnaire_task')
            ->whereNull('delete_time')
            ->field('COUNT(*) AS task_total,'
                . ' SUM(CASE WHEN status = ' . (int)CoupleQuestionnaireTask::STATUS_PENDING . ' THEN 1 ELSE 0 END) AS pending_count,'
                . ' SUM(CASE WHEN status = ' . (int)CoupleQuestionnaireTask::STATUS_VIEWED . ' THEN 1 ELSE 0 END) AS viewed_count,'
                . ' SUM(CASE WHEN status = ' . (int)CoupleQuestionnaireTask::STATUS_SUBMITTED . ' THEN 1 ELSE 0 END) AS submitted_count,'
                . ' SUM(CASE WHEN status = ' . (int)CoupleQuestionnaireTask::STATUS_CANCELLED . ' THEN 1 ELSE 0 END) AS cancelled_count,'
                . ' SUM(CASE WHEN status = ' . (int)CoupleQuestionnaireTask::STATUS_EXPIRED . ' THEN 1 ELSE 0 END) AS expired_count,'
                . ' SUM(CASE WHEN send_status = ' . (int)CoupleQuestionnaireTask::SEND_STATUS_PENDING . ' AND status IN (' . $submittableStatuses . ') THEN 1 ELSE 0 END) AS send_pending_count,'
                . ' SUM(CASE WHEN send_status = ' . (int)CoupleQuestionnaireTask::SEND_STATUS_SENT . ' THEN 1 ELSE 0 END) AS send_sent_count,'
                . ' SUM(CASE WHEN send_status = ' . (int)CoupleQuestionnaireTask::SEND_STATUS_FAILED . ' AND status IN (' . $submittableStatuses . ') THEN 1 ELSE 0 END) AS send_failed_count')
            ->find() ?: [];

        $taskTotal = (int)($taskRow['task_total'] ?? 0);
        $pendingCount = (int)($taskRow['pending_count'] ?? 0);
        $viewedCount = (int)($taskRow['viewed_count'] ?? 0);
        $submittedCount = (int)($taskRow['submitted_count'] ?? 0);
        $cancelledCount = (int)($taskRow['cancelled_count'] ?? 0);
        $expiredCount = (int)($taskRow['expired_count'] ?? 0);
        $effectiveTotal = max(0, $taskTotal - $cancelledCount);

        $bankTotalCount = (int)Db::name('couple_question_bank')->whereNull('delete_time')->count();
        $bankEnabledCount = (int)Db::name('couple_question_bank')
            ->whereNull('delete_time')
            ->where('status', CoupleQuestionBank::STATUS_ENABLED)
            ->count();

        return [
            'staff_total' => $staffTotal,
            'configured_count' => $configuredCount,
            'published_count' => $publishedCount,
            'unpublished_count' => max(0, $staffTotal - $publishedCount),
            'task_total' => $taskTotal,
            'pending_count' => $pendingCount,
            'viewed_count' => $viewedCount,
            'active_task_count' => $pendingCount + $viewedCount,
            'submitted_count' => $submittedCount,
            'cancelled_count' => $cancelledCount,
            'expired_count' => $expiredCount,
            'send_pending_count' => (int)($taskRow['send_pending_count'] ?? 0),
            'send_sent_count' => (int)($taskRow['send_sent_count'] ?? 0),
            'send_failed_count' => (int)($taskRow['send_failed_count'] ?? 0),
            'submit_rate' => $effectiveTotal > 0 ? round($submittedCount / $effectiveTotal * 100, 1) : 0.0,
            'bank_total_count' => $bankTotalCount,
            'bank_enabled_count' => $bankEnabledCount,
        ];
    }

    private static function formatTimeValue($value): string
    {
        if (is_numeric($value)) {
            return (int)$value > 0 ? date('Y-m-d H:i:s', (int)$value) : '';
        }
        return is_string($value) ? trim($value) : '';
    }

    private static function questionTypeOptions(): array
    {
        return [
            ['value' => 'text', 'label' => '短文本'],
            ['value' => 'textarea', 'label' => '文本'],
            ['value' => 'single', 'label' => '单选'],
            ['value' => 'multiple', 'label' => '多选'],
            ['value' => 'rating', 'label' => '评分'],
        ];
    }

    private static function defaultQuestionsFromBank(): array
    {
        $bank = self::bankList(['status' => CoupleQuestionBank::STATUS_ENABLED]);
        return array_slice(array_map(static function (array $item): array {
            return [
                'bank_id' => (int)($item['id'] ?? 0),
                'category' => (string)($item['category'] ?? ''),
                'type' => (string)($item['type'] ?? 'textarea'),
                'title' => (string)($item['title'] ?? ''),
                'placeholder' => (string)($item['placeholder'] ?? ''),
                'options' => $item['options'] ?? [],
                'required' => (int)($item['required'] ?? 0),
                'sort' => (int)($item['sort'] ?? 0),
            ];
        }, $bank), 0, 8);
    }

    private static function normalizeQuestions($questions): array
    {
        if (!is_array($questions)) {
            return [];
        }

        $normalized = [];
        foreach ($questions as $index => $question) {
            if (!is_array($question)) {
                continue;
            }
            $normalized[] = self::normalizeQuestion($question, true, $index);
        }

        usort($normalized, static function (array $a, array $b): int {
            return ((int)$b['sort'] <=> (int)$a['sort']) ?: ((int)$a['id'] <=> (int)$b['id']);
        });

        return array_values($normalized);
    }

    private static function normalizeQuestion(array $question, bool $allowGeneratedId = true, int $index = 0): array
    {
        $type = strtolower(trim((string)($question['type'] ?? $question['question_type'] ?? 'textarea')));
        if (!in_array($type, self::QUESTION_TYPES, true)) {
            $type = 'textarea';
        }

        $title = self::limitText((string)($question['title'] ?? $question['question'] ?? ''), 120);
        if ($title === '') {
            throw new \RuntimeException('题目标题不能为空');
        }

        $options = $question['options'] ?? [];
        if (!is_array($options)) {
            $options = [];
        }
        $options = array_values(array_filter(array_map(static function ($option): string {
            if (is_array($option)) {
                $option = $option['label'] ?? $option['text'] ?? $option['value'] ?? '';
            }
            return self::limitText((string)$option, 60);
        }, $options), static fn (string $option): bool => $option !== ''));

        if (in_array($type, ['single', 'multiple'], true) && count($options) < 2) {
            throw new \RuntimeException('单选或多选题至少需要两个选项');
        }

        return [
            'id' => (int)($question['id'] ?? 0) > 0
                ? (int)$question['id']
                : ($allowGeneratedId ? $index + 1 : 0),
            'bank_id' => (int)($question['bank_id'] ?? 0),
            'category' => self::limitText((string)($question['category'] ?? '补充说明'), 50),
            'type' => $type,
            'title' => $title,
            'placeholder' => self::limitText((string)($question['placeholder'] ?? ''), 120),
            'options' => $options,
            'required' => (int)($question['required'] ?? 0) ? 1 : 0,
            'sort' => (int)($question['sort'] ?? 0),
        ];
    }

    private static function normalizeAnswers(array $questions, array $answers): array
    {
        $answerMap = [];
        foreach ($answers as $answer) {
            if (!is_array($answer)) {
                continue;
            }
            $key = (string)($answer['key'] ?? $answer['id'] ?? '');
            if ($key !== '') {
                $answerMap[$key] = $answer['value'] ?? '';
            }
        }

        $result = [];
        foreach ($questions as $question) {
            $key = (string)($question['id'] ?? '');
            $rawValue = $answerMap[$key] ?? $answerMap[(string)($question['bank_id'] ?? '')] ?? null;
            $type = (string)($question['type'] ?? 'textarea');
            $options = array_values(array_map('strval', $question['options'] ?? []));

            if ($type === 'multiple') {
                $value = is_array($rawValue)
                    ? array_values(array_unique(array_filter(array_map('strval', $rawValue), static fn (string $item): bool => trim($item) !== '')))
                    : [];
                if (!empty($value) && !empty($options)) {
                    $invalid = array_values(array_diff($value, $options));
                    if (!empty($invalid)) {
                        throw new \RuntimeException('选项不合法：' . (string)$question['title']);
                    }
                }
            } elseif ($type === 'single') {
                $value = self::limitText(is_array($rawValue) ? (string)reset($rawValue) : (string)($rawValue ?? ''), 200);
                if ($value !== '' && !empty($options) && !in_array($value, $options, true)) {
                    throw new \RuntimeException('选项不合法：' . (string)$question['title']);
                }
            } elseif ($type === 'rating') {
                if ($rawValue === null || $rawValue === '') {
                    $value = '';
                } else {
                    if (is_array($rawValue) || !is_numeric($rawValue)) {
                        throw new \RuntimeException('评分不合法：' . (string)$question['title']);
                    }
                    $value = max(1, min(5, (int)$rawValue));
                }
            } else {
                $value = self::limitText(is_array($rawValue) ? implode('，', $rawValue) : (string)($rawValue ?? ''), 2000);
            }

            if ((int)($question['required'] ?? 0) === 1) {
                $empty = is_array($value) ? empty($value) : trim((string)$value) === '';
                if ($empty) {
                    throw new \RuntimeException('请填写必填项：' . (string)$question['title']);
                }
            }

            $result[] = [
                'key' => $key,
                'title' => (string)$question['title'],
                'type' => $type,
                'value' => $value,
            ];
        }

        return $result;
    }

    private static function limitText(string $value, int $length): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return mb_strlen($value, 'UTF-8') > $length
            ? mb_substr($value, 0, $length, 'UTF-8')
            : $value;
    }

    private static function encodeJsonArray(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '[]';
    }
}
