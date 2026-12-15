<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序新人问卷控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\controller;

use app\common\enum\ErrorCodeEnum;
use app\common\service\CoupleQuestionnaireService;
use app\common\service\SplitQuestionnaireService;

/**
 * 小程序新人问卷控制器
 */
class CoupleQuestionnaireController extends BaseApiController
{
    public array $notNeedLogin = [];

    /**
     * @notes 我的新人问卷列表
     * @return \think\response\Json
     */
    public function lists()
    {
        $result = CoupleQuestionnaireService::userTaskList($this->userId, $this->request->get());
        return $this->data($result);
    }

    /**
     * @notes 新人问卷详情
     * @return \think\response\Json
     */
    public function detail()
    {
        $id = (int)$this->request->get('id', 0);
        $result = CoupleQuestionnaireService::userTaskDetail($id, $this->userId);
        if (empty($result)) {
            return $this->fail('问卷不存在', [], 0, 1, ErrorCodeEnum::QUESTIONNAIRE_NOT_FOUND);
        }

        return $this->data($result);
    }

    /**
     * @notes 提交新人问卷
     * @return \think\response\Json
     */
    public function submit()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $answers = $this->request->post('answers', []);
            if ($id <= 0) {
                return $this->fail('请选择问卷', [], 0, 1, ErrorCodeEnum::VALIDATE_FAILED);
            }
            if (!is_array($answers)) {
                return $this->fail('答案格式错误', [], 0, 1, ErrorCodeEnum::VALIDATE_FAILED);
            }

            CoupleQuestionnaireService::submitUserAnswers($id, $this->userId, $answers);
            return $this->success('提交成功', ['id' => $id, 'submitted' => 1], 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * V11 第三期：保存双人分体问卷云草稿或提交（含公共字段乐观并发锁 + 保密隔离）
     */
    public function saveSplitSection()
    {
        try {
            $params = $this->request->post();
            $taskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
            $sectionKey = trim((string)($params['section_key'] ?? 'public'));
            $answers = is_array($params['answers'] ?? null) ? $params['answers'] : [];
            if ($taskId <= 0) {
                return $this->fail('请选择问卷任务');
            }
            $result = SplitQuestionnaireService::saveSection($taskId, $this->userId, $sectionKey, $answers, [
                'is_draft' => array_key_exists('is_draft', $params) ? !empty($params['is_draft']) : true,
                'secret_from_partner' => !empty($params['secret_from_partner']),
                'expected_field_versions' => is_array($params['expected_field_versions'] ?? null) ? $params['expected_field_versions'] : [],
                'force_overwrite' => !empty($params['force_overwrite']),
            ]);
            if (!empty($result['conflict'])) {
                return $this->data($result, '检测到另一半刚修改了部分公共内容，请核对后选择保留项');
            }
            return $this->success(!empty($result['is_draft']) ? '云草稿已保存' : '分区问卷已提交', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * V11 8.8 换人交接时，由内容本人显式授权或撤销服务人员查看其保密问卷答案
     */
    public function authorizeSecretStaff()
    {
        try {
            $params = $this->request->post();
            $taskId = (int)($params['id'] ?? $params['task_id'] ?? 0);
            $sectionKey = trim((string)($params['section_key'] ?? ''));
            $staffId = (int)($params['staff_id'] ?? 0);
            $grant = !array_key_exists('grant', $params) || !empty($params['grant']);
            $result = SplitQuestionnaireService::authorizeStaffForSecret($taskId, $sectionKey, $this->userId, $staffId, $grant);
            return $this->success($grant ? '已授权该服务人员查看保密内容' : '已撤销保密内容查看权限', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

}
