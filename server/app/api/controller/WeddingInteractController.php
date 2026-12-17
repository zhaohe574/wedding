<?php
declare(strict_types=1);

namespace app\api\controller;

use app\common\model\wedding\OrderWeddingInteractConfig;
use app\common\service\StaffService;
use app\common\service\WeddingWorkspaceAccessService;
use app\common\service\interact\WeddingInteractService;
use think\facade\Log;

/**
 * 婚礼现场互动「摇一摇 + 多屏投屏」前端/小程序/大屏 API 控制器（方案 A）。
 *
 * - 宾客热路径（guestReport / guestState）免平台登录，走无状态 HMAC 互动票据，严格 0 SQL；
 * - 大屏/导播主控台凭 8 位场控口令（pad_code）或只读副屏签名令牌（screen_token）访问；
 * - 服务人员作战舱接口凭登录态 + 订单铁三角权限校验访问。
 */
class WeddingInteractController extends BaseApiController
{
    public array $notNeedLogin = [
        'guestAuth',
        'guestJoin',
        'guestUploadAvatar',
        'guestUploadBlessingImage',
        'guestReport',
        'guestGameAction',
        'guestState',
        'guestHistory',
        'guestMyRooms',
        'guestFunnel',
        'guestTeamCard',
        'screenBoot',
        'screenState',
        'screenControl',
        'screenSettle',
        'screenVerifyPrize',
        'screenPrecheck',
        'screenSaveConfig',
        'screenUploadBg',
        'screenSaveRound',
        'screenDeleteRound',
        'screenReorderRounds',
        'screenSwitchMode',
        'screenClearRehearsal',
        'screenRecords',
        'screenBlessings',
        'screenQrcode',
    ];

    // ------------------------------------------------------------------
    // 宾客端（小程序免平台登录，走互动票据）
    // ------------------------------------------------------------------

    /** @notes 宾客扫码鉴权并签发 Workerman WS 票据 */
    public function guestAuth()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $configId = (int)$this->request->param('config_id', 0);
            if ($configId <= 0) {
                $orderId = (int)$this->request->param('order_id', 0);
                if ($orderId > 0) {
                    $configId = (int)WeddingInteractService::resolveOrCreateConfigByOrderId($orderId)->id;
                }
            }
            if ($configId <= 0) {
                throw new \RuntimeException('缺少互动房间参数');
            }
            return WeddingInteractService::guestAuth(
                $configId,
                trim((string)$this->request->param('code', '')),
                null,
                (int)$this->userId
            );
        });
    }

    /** @notes 宾客报名入场（支持 profile_first 600ms 审核降级与 quick_join 快速入场） */
    public function guestJoin()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $ticket = $this->readTicketParam();
            $params = $this->request->param();
            $params['user_id'] = (int)$this->userId;
            return WeddingInteractService::guestJoin($ticket, $params);
        });
    }

    /** @notes 宾客上传自定义头像（支持 multipart 免登录直传或相对路径，异步送审微信 media_check_async） */
    public function guestUploadAvatar()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $ticket = $this->readTicketParam();
            $file = $this->request->file('file');
            if ($file !== null) {
                return WeddingInteractService::guestUploadAvatarFile($ticket, $file);
            }
            return WeddingInteractService::guestUploadAvatar(
                $ticket,
                trim((string)$this->request->param('avatar', ''))
            );
        });
    }

    /** @notes 宾客免登录上传祝福墙合影照片（凭互动票据鉴权，返回相对路径供 blessing_send 送异步图审） */
    public function guestUploadBlessingImage()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $ticket = $this->readTicketParam();
            $file = $this->request->file('file');
            if ($file === null) {
                throw new \RuntimeException('请上传祝福照片文件');
            }
            return WeddingInteractService::guestUploadBlessingImage($ticket, $file);
        });
    }

    /** @notes A类热路径（0 SQL）：HTTP 终值与常规上报兜底接口（WS 断链自动降级） */
    public function guestReport()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            return WeddingInteractService::guestReportHot(
                $this->readTicketParam(),
                $this->request->param()
            );
        });
    }

    /** @notes 宾客多游戏实时互动动作入口（红包雨上报 / 星河集福气等） */
    public function guestGameAction()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            return WeddingInteractService::guestGameAction(
                $this->readTicketParam(),
                $this->request->param()
            );
        });
    }

    /** @notes A类热路径（0 SQL 缓存命中）：宾客同步当前状态与冻结成绩 */
    public function guestState()
    {
        return $this->guard(function (): array {
            return WeddingInteractService::guestStateHot($this->readTicketParam());
        });
    }

    /** @notes 宾客查看全部轮次获奖记录与个人全部领奖码 */
    public function guestHistory()
    {
        return $this->guard(function (): array {
            return WeddingInteractService::guestHistory($this->readTicketParam());
        });
    }

    /** @notes 个人中心查询当前用户参与过或所属婚礼的互动房间列表 */
    public function guestMyRooms()
    {
        return $this->guard(function (): array {
            return WeddingInteractService::listUserInteractRooms((int)$this->userId);
        });
    }

    /** @notes 宾客互动获客漏斗打点（名片点击 / 看服务人员 / 查档期） */
    public function guestFunnel()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $claims = WeddingInteractService::getTicketSigner()->verify($this->readTicketParam());
            if ($claims === null || $claims['role'] !== 'guest') {
                throw new \RuntimeException('互动票据无效');
            }
            $event = trim((string)$this->request->param('event', ''));
            if (!in_array($event, WeddingInteractService::PUBLIC_FUNNEL_EVENTS, true)) {
                throw new \RuntimeException('无效的漏斗事件类型');
            }
            if (!$claims['is_rehearsal']) {
                WeddingInteractService::recordGuestFunnelEvent(
                    $claims['config_id'],
                    $claims['subject'],
                    $event,
                    (int)$this->userId,
                    (int)$this->request->param('order_id', 0)
                );
            }
            return ['ok' => true];
        });
    }

    /** @notes 完赛团队名片与声音纪念卡入口 */
    public function guestTeamCard()
    {
        return $this->guard(function (): array {
            $claims = WeddingInteractService::getTicketSigner()->verify($this->readTicketParam());
            if ($claims === null || $claims['role'] !== 'guest') {
                throw new \RuntimeException('互动票据无效或已过期，请重新扫码');
            }
            $ticketConfigId = (int)($claims['config_id'] ?? 0);
            if ($ticketConfigId <= 0) {
                throw new \RuntimeException('缺少房间参数');
            }
            $reqConfigId = (int)$this->request->param('config_id', 0);
            if ($reqConfigId > 0 && $reqConfigId !== $ticketConfigId) {
                throw new \RuntimeException('房间参数与互动票据不匹配');
            }
            return WeddingInteractService::getTeamCard($ticketConfigId);
        });
    }

    // ------------------------------------------------------------------
    // PC 导播主控台 & 多屏投屏（凭 8 位 pad_code 或只读 screen_token）
    // ------------------------------------------------------------------

    /** @notes 大屏/导播台初始化（返回房间配置、轮次、WS 票据及多屏副屏令牌） */
    public function screenBoot()
    {
        return $this->guard(function (): array {
            $screenToken = trim((string)$this->request->param('screen_token', ''));
            if ($screenToken !== '') {
                $resolved = WeddingInteractService::resolveConfigByScreenToken($screenToken);
                $detail = WeddingInteractService::getConfigDetail((int)$resolved['config']->id, false);
                $isReh = (string)$resolved['config']->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
                $detail['screen_role'] = $resolved['screen_role'];
                $detail['read_only'] = true;
                $detail['screen_ws_ticket'] = WeddingInteractService::getTicketSigner()->issue(
                    (int)$resolved['config']->id,
                    $isReh,
                    'slave_' . $resolved['screen_role'] . '_' . bin2hex(random_bytes(3)),
                    'screen',
                    12 * 3600 * 1000
                );
                return $detail;
            }

            $padCode = trim((string)$this->request->param('pad_code', ''));
            $resolved = WeddingInteractService::resolveConfigByPadCode($padCode, $this->request->ip());
            $detail = WeddingInteractService::getConfigDetail((int)$resolved['config']->id, true);
            $detail['screen_role'] = 'console';
            $detail['read_only'] = false;
            return $detail;
        });
    }

    /** @notes 大屏状态与排行榜 HTTP 兜底查询 */
    public function screenState()
    {
        return $this->guard(function (): array {
            $token = trim((string)$this->request->param('screen_token', ''));
            $screen = $token !== '' ? WeddingInteractService::resolveConfigByScreenToken($token) : null;
            $cfg = $screen['config'] ?? $this->resolveConsoleWriteConfig();
            $isReh = (string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
            $primary = $screen ? $screen['screen_role'] === 'main' : $this->request->param('view') === 'stage';
            if ($primary && $this->request->param('stage_check') === 1) {
                WeddingInteractService::recordStageCheck((int)$cfg->id, $isReh, $this->request->param());
            }
            return WeddingInteractService::screenStateHot(
                (int)$cfg->id,
                $isReh,
                (int)$this->request->param('limit', 10)
            );
        });
    }

    /** @notes 导播主控台状态跃迁（start / cancel_countdown / early_stop / cancel / switch_scene） */
    public function screenControl()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::controlAction(
                (int)$cfg->id,
                trim((string)$this->request->param('action', '')),
                $this->request->param()
            );
        });
    }

    /** @notes 导播主控台触发结算 */
    public function screenSettle()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::controlAction((int)$cfg->id, 'settle', $this->request->param());
        });
    }

    /** @notes 导播主控台原子核销 4 位领奖码 */
    public function screenVerifyPrize()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            $isReh = (string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
            return WeddingInteractService::verifyPrizeClaim(
                (int)$cfg->id,
                $isReh,
                trim((string)$this->request->param('claim_code', '')),
                'console',
                0
            );
        });
    }

    /** @notes 导播主控台开赛前 6 项自检 */
    public function screenPrecheck()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::precheck((int)$cfg->id);
        });
    }

    public function screenSaveConfig()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::saveConfig((int)$cfg->id, $this->request->param());
        });
    }

    /** @notes 导播主控台上传自定义大屏背景图 */
    public function screenUploadBg()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            $file = $this->request->file('file');
            if ($file === null) {
                throw new \RuntimeException('请选择要上传的背景图片');
            }
            return WeddingInteractService::uploadScreenBackground((int)$cfg->id, $file);
        });
    }

    public function screenSaveRound()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::saveRound((int)$cfg->id, $this->request->param());
        });
    }

    public function screenDeleteRound()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::deleteRound((int)$cfg->id, (int)$this->request->param('round_id', 0));
        });
    }

    /** @notes 导播主控台调整轮次顺序 */
    public function screenReorderRounds()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            $isReh = isset($this->request->param()['is_rehearsal'])
                ? !empty($this->request->param('is_rehearsal'))
                : ((string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
            $roundIds = $this->request->param('round_ids', []);
            if (!is_array($roundIds)) {
                $roundIds = [];
            }
            return WeddingInteractService::reorderRounds((int)$cfg->id, $isReh, $roundIds);
        });
    }

    public function screenSwitchMode()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::switchMode((int)$cfg->id, trim((string)$this->request->param('mode', 'live')));
        });
    }

    public function screenClearRehearsal()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::clearRehearsal((int)$cfg->id);
        });
    }

    public function screenRecords()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveConsoleWriteConfig();
            return WeddingInteractService::listRecords((int)$cfg->id, $this->request->param());
        });
    }

    /** @notes 大屏/导播台获取祝福弹幕墙列表（大屏只读仅返回 approved，导播台传 include_all=1 可看全部） */
    public function screenBlessings()
    {
        return $this->guard(function (): array {
            $includeAll = !empty($this->request->param('include_all', 0));
            $cfg = $includeAll ? $this->resolveConsoleWriteConfig() : $this->resolveScreenReadConfig();
            $isReh = isset($this->request->param()['is_rehearsal'])
                ? !empty($this->request->param('is_rehearsal'))
                : ((string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
            $roundId = (int)$this->request->param('round_id', 0);
            $limit = (int)$this->request->param('limit', 60);
            return WeddingInteractService::listBlessings((int)$cfg->id, $isReh, $roundId, $includeAll, $limit);
        });
    }

    /** @notes 获取本场婚礼互动宾客扫码入场微信小程序码 */
    public function screenQrcode()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveScreenReadConfig();
            $refresh = !empty($this->request->param('refresh', 0));
            return WeddingInteractService::getGuestEntryQrcode((int)$cfg->id, $refresh);
        });
    }

    // ------------------------------------------------------------------
    // 服务人员移动端作战舱（登录态 + 订单铁三角权限）
    // ------------------------------------------------------------------

    public function staffBoot()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::getConfigDetail((int)$cfg->id, true);
        });
    }

    public function staffControl()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::controlAction(
                (int)$cfg->id,
                trim((string)$this->request->param('action', '')),
                $this->request->param()
            );
        });
    }

    public function staffSettle()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::controlAction((int)$cfg->id, 'settle', $this->request->param());
        });
    }

    public function staffVerifyPrize()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $staffId = $this->requireStaffId();
            $cfg = $this->resolveStaffOrderConfig();
            $isReh = (string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
            return WeddingInteractService::verifyPrizeClaim(
                (int)$cfg->id,
                $isReh,
                trim((string)$this->request->param('claim_code', '')),
                'staff',
                $staffId
            );
        });
    }

    public function staffSwitchMode()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::switchMode((int)$cfg->id, trim((string)$this->request->param('mode', 'live')));
        });
    }

    public function staffClearRehearsal()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::clearRehearsal((int)$cfg->id);
        });
    }

    public function staffSaveConfig()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::saveConfig((int)$cfg->id, $this->request->param());
        });
    }

    public function staffSaveRound()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::saveRound((int)$cfg->id, $this->request->param());
        });
    }

    public function staffDeleteRound()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::deleteRound((int)$cfg->id, (int)$this->request->param('round_id', 0));
        });
    }

    public function staffRecords()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::listRecords((int)$cfg->id, $this->request->param());
        });
    }

    /** @notes 服务人员作战舱拉取祝福弹幕墙列表（含待审/已隐藏，便于现场管理与撤回） */
    public function staffBlessings()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveStaffOrderConfig();
            $isReh = isset($this->request->param()['is_rehearsal'])
                ? !empty($this->request->param('is_rehearsal'))
                : ((string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
            $roundId = (int)$this->request->param('round_id', 0);
            $includeAll = array_key_exists('include_all', $this->request->param())
                ? !empty($this->request->param('include_all'))
                : true;
            $limit = (int)$this->request->param('limit', 60);
            return WeddingInteractService::listBlessings((int)$cfg->id, $isReh, $roundId, $includeAll, $limit);
        });
    }

    public function staffState()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveStaffOrderConfig();
            $isReh = (string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
            return WeddingInteractService::screenStateHot(
                (int)$cfg->id,
                $isReh,
                (int)$this->request->param('limit', 10)
            );
        });
    }

    public function staffQrcode()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveStaffOrderConfig();
            $refresh = !empty($this->request->param('refresh', 0));
            return WeddingInteractService::getGuestEntryQrcode((int)$cfg->id, $refresh);
        });
    }

    public function staffPrecheck()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveStaffOrderConfig();
            return WeddingInteractService::precheck((int)$cfg->id);
        });
    }

    // ------------------------------------------------------------------
    // 内部鉴权辅助
    // ------------------------------------------------------------------

    private function readTicketParam(): string
    {
        foreach (['x-interact-ticket', 'x-shake-ticket'] as $headerName) {
            $t = trim((string)$this->request->header($headerName, ''));
            if ($t !== '') {
                return $t;
            }
        }
        return trim((string)$this->request->param('ticket', ''));
    }

    private function resolveScreenReadConfig(): OrderWeddingInteractConfig
    {
        $screenToken = trim((string)$this->request->param('screen_token', ''));
        if ($screenToken !== '') {
            return WeddingInteractService::resolveConfigByScreenToken($screenToken)['config'];
        }
        return $this->resolveConsoleWriteConfig();
    }

    private function resolveConsoleWriteConfig(): OrderWeddingInteractConfig
    {
        $padCode = trim((string)$this->request->param('pad_code', ''));
        if ($padCode === '') {
            $padCode = trim((string)$this->request->header('x-pad-code', ''));
        }
        return WeddingInteractService::resolveConfigByPadCode($padCode, $this->request->ip())['config'];
    }

    private function requireStaffId(): int
    {
        $staffId = StaffService::getStaffIdByUserId($this->userId);
        if ($staffId <= 0) {
            throw new \RuntimeException('请先绑定服务人员身份');
        }
        return $staffId;
    }

    private function resolveStaffOrderConfig(): OrderWeddingInteractConfig
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            throw new \RuntimeException('请选择订单');
        }
        $staffId = $this->requireStaffId();
        $role = WeddingWorkspaceAccessService::resolveRole($staffId, $orderId);
        if (empty($role['allowed'])) {
            throw new \RuntimeException('无权操作该婚礼订单的互动配置');
        }
        return WeddingInteractService::resolveOrCreateConfigByOrderId($orderId);
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new \RuntimeException('仅支持 POST 请求');
        }
    }

    private function guard(callable $handler)
    {
        try {
            return $this->data($handler());
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::error(sprintf(
                    '[WeddingInteract] %s in %s:%d: %s',
                    get_class($e),
                    $e->getFile(),
                    $e->getLine(),
                    $e->getMessage()
                ));
            } catch (\Throwable $logError) {
            }
            $isDebug = false;
            try {
                $isDebug = function_exists('app') && app()->isDebug();
            } catch (\Throwable $debugError) {
            }
            return $this->fail($isDebug ? $e->getMessage() : '系统繁忙，请稍后重试');
        }
    }
}
