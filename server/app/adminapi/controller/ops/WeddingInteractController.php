<?php
declare(strict_types=1);

namespace app\adminapi\controller\ops;

use app\adminapi\controller\BaseAdminController;
use app\common\model\wedding\OrderWeddingInteractConfig;
use app\common\service\StaffService;
use app\common\service\WeddingWorkspaceAccessService;
use app\common\service\interact\WeddingInteractService;
use think\facade\Log;

/**
 * 婚礼现场互动「摇一摇 + 多屏投屏」运营后台控制器。
 */
class WeddingInteractController extends BaseAdminController
{
    public function detail()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveAdminOrderConfig();
            $detail = WeddingInteractService::getConfigDetail((int)$cfg->id, true);
            $detail['funnel'] = WeddingInteractService::getFunnelStats((int)$cfg->id);
            return $detail;
        });
    }

    public function saveConfig()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            $photo = $this->request->file('photo');
            if ($photo) {
                return WeddingInteractService::uploadScreenBackground((int)$cfg->id, $photo);
            }
            return WeddingInteractService::saveConfig((int)$cfg->id, $this->request->param());
        });
    }

    public function saveRound()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::saveRound((int)$cfg->id, $this->request->param());
        });
    }

    public function deleteRound()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::deleteRound((int)$cfg->id, (int)$this->request->param('round_id', 0));
        });
    }

    public function reorderRounds()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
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

    public function switchMode()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::switchMode((int)$cfg->id, trim((string)$this->request->param('mode', 'live')));
        });
    }

    public function clearRehearsal()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::clearRehearsal((int)$cfg->id);
        });
    }

    public function records()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::listRecords((int)$cfg->id, $this->request->param());
        });
    }

    public function blessings()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveAdminOrderConfig();
            $params = $this->request->param();
            $isReh = isset($params['is_rehearsal'])
                ? !empty($params['is_rehearsal'])
                : ((string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
            $roundId = (int)($params['round_id'] ?? 0);
            $includeAll = array_key_exists('include_all', $params) ? !empty($params['include_all']) : true;
            $limit = (int)($params['limit'] ?? 100);
            return WeddingInteractService::listBlessings((int)$cfg->id, $isReh, $roundId, $includeAll, $limit);
        });
    }

    public function hideBlessing()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::controlAction((int)$cfg->id, 'blessing_hide', $this->request->param());
        });
    }

    public function verifyPrize()
    {
        return $this->guard(function (): array {
            $this->requirePost();
            $cfg = $this->resolveAdminOrderConfig();
            $isReh = isset($this->request->param()['is_rehearsal'])
                ? !empty($this->request->param('is_rehearsal'))
                : ((string)$cfg->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
            return WeddingInteractService::verifyPrizeClaim(
                (int)$cfg->id,
                $isReh,
                trim((string)$this->request->param('claim_code', '')),
                'admin',
                (int)$this->adminId
            );
        });
    }

    public function funnelStats()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::getFunnelStats((int)$cfg->id);
        });
    }

    public function precheck()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveAdminOrderConfig();
            return WeddingInteractService::precheck((int)$cfg->id);
        });
    }

    public function qrcode()
    {
        return $this->guard(function (): array {
            $cfg = $this->resolveAdminOrderConfig();
            $refresh = !empty($this->request->param('refresh', 0));
            return WeddingInteractService::getGuestEntryQrcode((int)$cfg->id, $refresh);
        });
    }

    private function resolveAdminOrderConfig(): OrderWeddingInteractConfig
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            throw new \RuntimeException('请选择订单');
        }
        $isPlatformAdmin = !StaffService::isStaffRole($this->adminInfo);
        if (!$isPlatformAdmin) {
            $staffId = $this->staffScopeId();
            if ($staffId <= 0) {
                throw new \RuntimeException('未绑定服务人员档案');
            }
            $role = WeddingWorkspaceAccessService::resolveRole($staffId, $orderId);
            if (empty($role['allowed'])) {
                throw new \RuntimeException('无权访问该订单的互动配置');
            }
        }
        return WeddingInteractService::resolveOrCreateConfigByOrderId($orderId);
    }

    private function staffScopeId(): int
    {
        return StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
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
                    '[WeddingInteractAdmin] %s in %s:%d: %s',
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
