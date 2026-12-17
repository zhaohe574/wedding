<?php
declare(strict_types=1);

namespace app\common\command;

use app\common\service\interact\WeddingInteractService;
use app\common\service\interact\ws\ShakeWsGatewayServer;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use Workerman\Worker;

/**
 * 婚礼现场互动独立 Workerman WebSocket 网关启动指令（方案 A）。
 *
 * 用法：
 *   前台运行（推荐给 systemd 托管）：php think interact:ws start
 *   后台守护运行：php think interact:ws start --daemon
 *   停止 / 状态：php think interact:ws stop | status
 */
class InteractWsGateway extends Command
{
    protected function configure()
    {
        $this->setName('interact:ws')
            ->addArgument('action', Argument::OPTIONAL, 'start|stop|restart|reload|status', 'start')
            ->addOption('daemon', 'd', Option::VALUE_NONE, '以守护进程模式运行')
            ->addOption('host', null, Option::VALUE_OPTIONAL, '监听地址', (string)(getenv('INTERACT_WS_HOST') ?: '127.0.0.1'))
            ->addOption('port', 'p', Option::VALUE_OPTIONAL, '监听端口', (string)(getenv('INTERACT_WS_PORT') ?: '2346'))
            ->addOption('workers', 'w', Option::VALUE_OPTIONAL, 'Worker 进程数（Linux 推荐 2~4）', (string)(getenv('INTERACT_WS_WORKERS') ?: (DIRECTORY_SEPARATOR === '\\' ? '1' : '4')))
            ->setDescription('启动婚礼现场互动 Workerman WebSocket 独立实时网关');
    }

    protected function execute(Input $input, Output $output)
    {
        $action = trim((string)$input->getArgument('action'));
        if (!in_array($action, ['start', 'stop', 'restart', 'reload', 'status', 'connections'], true)) {
            $output->writeln('不支持的动作: ' . $action);
            return 1;
        }

        $host = trim((string)$input->getOption('host')) ?: '127.0.0.1';
        $port = max(1024, min(65535, (int)$input->getOption('port')));
        $workers = max(1, min(16, (int)$input->getOption('workers')));
        $redisCfg = WeddingInteractService::getRedisConfig();
        $runtimeDir = runtime_path() . 'interact_ws' . DIRECTORY_SEPARATOR;
        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0755, true);
        }

        // 规范化 Workerman argv：
        // - Linux 由 Workerman 从 $argv[1] 解析 start/stop/status 与 -d；
        // - Windows 仅支持单进程模式，若 $argv 含第 2 个参数会被 Workerman 当作多文件脚本列表导致无法监听。
        if (DIRECTORY_SEPARATOR === '\\') {
            $wmArgv = ['interact:ws', '-q'];
        } else {
            $wmArgv = ['interact:ws', $action];
            if ($input->getOption('daemon')) {
                $wmArgv[] = '-d';
            }
        }
        global $argv, $argc;
        $argv = $wmArgv;
        $argc = count($wmArgv);
        $_SERVER['argv'] = $wmArgv;
        $_SERVER['argc'] = $argc;

        $server = new ShakeWsGatewayServer([
            'listen' => sprintf('websocket://%s:%d', $host, $port),
            'workers' => $workers,
            'reuse_port' => DIRECTORY_SEPARATOR !== '\\',
            'redis_host' => $redisCfg['host'],
            'redis_port' => $redisCfg['port'],
            'redis_pass' => $redisCfg['password'],
            'redis_db' => $redisCfg['db'],
            'ticket_secret' => WeddingInteractService::getTicketSecret(),
            'screen_tick_sec' => 0.25,
            'pid_file' => $runtimeDir . 'interact_ws.pid',
            'log_file' => $runtimeDir . 'interact_ws.log',
        ]);

        $server->buildWorker();
        Worker::runAll();
        return 0;
    }
}
