<?php
// +----------------------------------------------------------------------
// | 小程序分享图片配置与服务端渲染回归测试（20261206ShareImg）
// +----------------------------------------------------------------------
// | 覆盖：
// | 1) computeDrawGeometry 归一化几何：竖图/横图在 scale=1.0/1.5/0.6/0.5、
// |    正负位移与钳制边界下的结果；
// | 2) renderFramedJpeg（Imagick 优先）与 renderFramedJpegByGd 输出 750×600 / 480×480，
// |    scale=0.5 时四角留白为配置底色；
// | 3) 端到端：savePageConfig / getAdminConfig / getPublicConfig / IndexLogic::getConfigData；
// |    签名复用、参数变更重绘、关闭启用后下架、detail 页 priority 切换；
// | 4) AdminPermissionService 依赖包含分享图接口。
// |
// | 执行：php server/tests/regression/MiniappShareConfigTest.php
// | 说明：la_config 记录先快照后恢复；临时源图与成品图 finally 中物理删除。
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\api\logic\IndexLogic;
use app\common\cache\ConfigCache;
use app\common\service\AdminPermissionService;
use app\common\service\MiniappShareConfigService;
use think\facade\Db;

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App(dirname(__DIR__, 2));
$app->initialize();

final class MiniappShareConfigTest
{
    private int $assertions = 0;

    private string $token = '';

    /** 相对 public 的测试源图路径 */
    private string $sourceRelative = '';

    private string $sourceAbsolute = '';

    /** @var string[] 临时输出文件绝对路径 */
    private array $tempFiles = [];

    /** @var string[] 测试生成的成品图相对路径 */
    private array $renderedRelatives = [];

    /** @var array<string, array|null> 页面配置快照 */
    private array $snapshots = [];

    public function run(): void
    {
        $this->token = date('YmdHis') . random_int(1000, 9999);

        try {
            $this->snapshotConfig(['index', 'staff_detail']);
            $this->prepareSourceImage();
            $this->testGeometry();
            $this->testRendering();
            $this->testEndToEnd();
            $this->testPermissionDependencies();
        } finally {
            $this->cleanup();
        }

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    // 1) 归一化几何
    private function testGeometry(): void
    {
        // 竖图 900×1200 → 5:4 画布，scale=1.0 铺满居中
        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 750, 600, 1.0, 0.0, 0.0);
        $this->assertSame(750, $geo['draw_w'], '竖图 scale=1.0 必须铺满画布宽');
        $this->assertSame(1000, $geo['draw_h'], '竖图 scale=1.0 高度按比例');
        $this->assertSame(0, $geo['left'], '竖图 scale=1.0 水平居中');
        $this->assertSame(-200, $geo['top'], '竖图 scale=1.0 垂直居中');

        // scale=1.5 放大
        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 750, 600, 1.5, 0.0, 0.0);
        $this->assertSame(1125, $geo['draw_w'], '竖图 scale=1.5 放大宽度');
        $this->assertSame(1500, $geo['draw_h'], '竖图 scale=1.5 放大高度');
        $this->assertSame(-188, $geo['left'], '竖图 scale=1.5 水平居中');
        $this->assertSame(-450, $geo['top'], '竖图 scale=1.5 垂直居中');

        // scale=0.6 缩小留白
        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 750, 600, 0.6, 0.0, 0.0);
        $this->assertSame(450, $geo['draw_w'], '竖图 scale=0.6 缩小宽度');
        $this->assertSame(600, $geo['draw_h'], '竖图 scale=0.6 缩小高度');
        $this->assertSame(150, $geo['left'], '竖图 scale=0.6 水平居中留白');
        $this->assertSame(0, $geo['top'], '竖图 scale=0.6 垂直贴边');

        // scale=0.5 四角留白（渲染断言用）
        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 750, 600, 0.5, 0.0, 0.0);
        $this->assertSame(375, $geo['draw_w'], '竖图 scale=0.5 缩小宽度');
        $this->assertSame(500, $geo['draw_h'], '竖图 scale=0.5 缩小高度');
        $this->assertSame(188, $geo['left'], '竖图 scale=0.5 水平居中留白');
        $this->assertSame(50, $geo['top'], '竖图 scale=0.5 垂直居中留白');

        // 横图 1200×900 → 5:4 画布
        $geo = MiniappShareConfigService::computeDrawGeometry(1200, 900, 750, 600, 1.0, 0.0, 0.0);
        $this->assertSame(800, $geo['draw_w'], '横图 scale=1.0 铺满画布高');
        $this->assertSame(600, $geo['draw_h'], '横图 scale=1.0 高度等于画布高');
        $this->assertSame(-25, $geo['left'], '横图 scale=1.0 水平居中（左右对称溢出）');
        $this->assertSame(0, $geo['top'], '横图 scale=1.0 垂直贴边');

        // 正负位移：offset_x=50 右移半个画布，offset_y=-50 上移半个画布
        $geo = MiniappShareConfigService::computeDrawGeometry(1200, 900, 750, 600, 1.0, 50.0, -50.0);
        $this->assertSame(350, $geo['left'], '正位移 offset_x=50 必须右移 375px');
        $this->assertSame(-300, $geo['top'], '负位移 offset_y=-50 必须上移 300px');
        $this->assertSame(50.0, $geo['offset_x'], 'offset_x 原样回传');
        $this->assertSame(-50.0, $geo['offset_y'], 'offset_y 原样回传');

        // 负向边界位移
        $geo = MiniappShareConfigService::computeDrawGeometry(1200, 900, 750, 600, 1.0, -100.0, 0.0);
        $this->assertSame(-775, $geo['left'], 'offset_x=-100 必须左移整画布');

        // 朋友圈 1:1 画布：竖图居中溢出
        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 480, 480, 1.0, 0.0, 0.0);
        $this->assertSame(480, $geo['draw_w'], '竖图 1:1 画布宽度铺满');
        $this->assertSame(640, $geo['draw_h'], '竖图 1:1 画布高度按比例');
        $this->assertSame(0, $geo['left'], '竖图 1:1 画布水平居中');
        $this->assertSame(-80, $geo['top'], '竖图 1:1 画布垂直居中');

        // 钳制：scale 上限 3.0、下限 0.5；位移上下限 ±100
        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 750, 600, 5.0, 200.0, -200.0);
        $this->assertSame(3.0, $geo['scale'], 'scale 上限必须钳制到 3.0');
        $this->assertSame(100.0, $geo['offset_x'], 'offset_x 上限必须钳制到 100');
        $this->assertSame(-100.0, $geo['offset_y'], 'offset_y 下限必须钳制到 -100');
        $this->assertSame(2250, $geo['draw_w'], '钳制后放大宽度');
        $this->assertSame(3000, $geo['draw_h'], '钳制后放大高度');
        $this->assertSame(0, $geo['left'], '钳制后水平位置');
        $this->assertSame(-1800, $geo['top'], '钳制后垂直位置');

        $geo = MiniappShareConfigService::computeDrawGeometry(900, 1200, 750, 600, 0.1, 0.0, 0.0);
        $this->assertSame(0.5, $geo['scale'], 'scale 下限必须钳制到 0.5');
    }

    // 2) 服务端渲染
    private function testRendering(): void
    {
        $cases = [
            ['w' => MiniappShareConfigService::APP_MESSAGE_WIDTH, 'h' => MiniappShareConfigService::APP_MESSAGE_HEIGHT],
            ['w' => MiniappShareConfigService::TIMELINE_WIDTH, 'h' => MiniappShareConfigService::TIMELINE_HEIGHT],
        ];

        foreach ($cases as $case) {
            $frameW = (int)$case['w'];
            $frameH = (int)$case['h'];

            $imagickPath = $this->tempPath('imagick');
            $this->assertTrue(
                MiniappShareConfigService::renderFramedJpeg($this->sourceRelative, $frameW, $frameH, 0.5, 0.0, 0.0, '#14110F', $imagickPath),
                'renderFramedJpeg 必须渲染成功：' . $frameW . '×' . $frameH
            );
            $this->assertJpegFrame($imagickPath, $frameW, $frameH, 'Imagick');

            $gdPath = $this->tempPath('gd');
            $this->assertTrue(
                MiniappShareConfigService::renderFramedJpegByGd($this->sourceRelative, $frameW, $frameH, 0.5, 0.0, 0.0, '#14110F', $gdPath),
                'renderFramedJpegByGd 必须渲染成功：' . $frameW . '×' . $frameH
            );
            $this->assertJpegFrame($gdPath, $frameW, $frameH, 'GD');
        }
    }

    // 3) 端到端
    private function testEndToEnd(): void
    {
        $payload = [
            'page_key' => 'index',
            'enabled' => 1,
            'app_message' => [
                'source_image' => $this->sourceRelative,
                'offset_x' => 0,
                'offset_y' => 0,
                'scale' => 1.0,
                'bg_color' => '#14110F',
            ],
            'timeline' => [
                'use_same_source' => 1,
            ],
        ];

        $saved = MiniappShareConfigService::savePageConfig('index', $payload);
        $this->assertSame(1, (int)$saved['enabled'], 'index 保存后必须启用');
        $this->assertSame('override', (string)$saved['priority'], '不支持切换的页面必须固定为默认优先级');
        $this->assertTrue((string)$saved['app_message']['rendered_image'] !== '', '5:4 成品图必须生成');
        $this->assertTrue((string)$saved['timeline']['rendered_image'] !== '', '1:1 成品图必须生成');

        $record = $this->rawRecord('index');
        $appRendered = (string)$record['app_message']['rendered_image'];
        $timelineRendered = (string)$record['timeline']['rendered_image'];
        $this->trackRendered($appRendered);
        $this->trackRendered($timelineRendered);
        $this->assertTrue(is_file($this->publicPath($appRendered)), '5:4 成品图必须真实落盘');
        $this->assertTrue(is_file($this->publicPath($timelineRendered)), '1:1 成品图必须真实落盘');
        $this->assertImageSize($this->publicPath($appRendered), 750, 600, '5:4 成品图尺寸');
        $this->assertImageSize($this->publicPath($timelineRendered), 480, 480, '1:1 成品图尺寸');

        $public = MiniappShareConfigService::getPublicConfig();
        $this->assertTrue(isset($public['index']), '启用且已渲染的页面必须下发公开配置');
        $this->assertSame('override', (string)$public['index']['priority'], '公开配置必须带优先级');
        $this->assertTrue((string)$public['index']['app_message'] !== '', '公开配置 5:4 地址非空');
        $this->assertTrue((string)$public['index']['timeline'] !== '', '公开配置 1:1 地址非空');

        $configData = IndexLogic::getConfigData();
        $this->assertTrue(isset($configData['share_images']), 'getConfigData 必须下发 share_images');
        $this->assertTrue(isset($configData['share_images']['index']), 'share_images 必须包含已配置页面');

        $admin = MiniappShareConfigService::getAdminConfig();
        $this->assertSame(14, count($admin['pages']), '后台配置必须覆盖 14 个页面定义');
        $indexAdmin = null;
        foreach ($admin['pages'] as $page) {
            if ((string)$page['key'] === 'index') {
                $indexAdmin = $page;
                break;
            }
        }
        $this->assertTrue($indexAdmin !== null, '后台配置必须包含 index 页面');
        $this->assertTrue(
            strpos((string)$indexAdmin['app_message']['rendered_image'], (string)$record['app_message']['rendered_image']) !== false,
            '后台视图必须返回完整访问 URL'
        );

        // 相同参数：命中签名复用，路径不变
        $again = MiniappShareConfigService::savePageConfig('index', $payload);
        $recordAgain = $this->rawRecord('index');
        $this->assertSame($appRendered, (string)$recordAgain['app_message']['rendered_image'], '相同参数必须复用已有成品图');
        $this->assertSame($timelineRendered, (string)$recordAgain['timeline']['rendered_image'], '相同参数必须复用已有 1:1 成品图');
        $this->assertTrue((string)$again['app_message']['rendered_image'] !== '', '复用后仍返回成品图地址');

        // 修改 offset_y：签名变化，重新生成
        $payload['app_message']['offset_y'] = 30;
        MiniappShareConfigService::savePageConfig('index', $payload);
        $recordMoved = $this->rawRecord('index');
        $movedApp = (string)$recordMoved['app_message']['rendered_image'];
        $this->trackRendered($movedApp);
        $this->assertTrue($movedApp !== $appRendered, '参数变更必须重新生成 5:4 成品图');
        $this->assertTrue(is_file($this->publicPath($movedApp)), '重绘成品图必须真实落盘');
        $this->assertSame(
            $timelineRendered,
            (string)$recordMoved['timeline']['rendered_image'],
            '仅调整 5:4 参数时 1:1 成品图必须命中签名复用'
        );

        // 关闭启用：公开配置不再返回
        MiniappShareConfigService::savePageConfig('index', ['page_key' => 'index', 'enabled' => 0]);
        $publicAfterDisable = MiniappShareConfigService::getPublicConfig();
        $this->assertFalse(isset($publicAfterDisable['index']), '关闭启用后不得下发该页公开配置');
        $this->assertSame(0, (int)$this->rawRecord('index')['enabled'], '关闭启用必须落库');

        // detail 页 priority 切换
        $detail = MiniappShareConfigService::savePageConfig('staff_detail', ['page_key' => 'staff_detail', 'priority' => 'override']);
        $this->assertSame('override', (string)$detail['priority'], 'detail 页必须支持切换为 override');
        $this->assertSame('override', (string)$this->rawRecord('staff_detail')['priority'], 'detail 页 override 必须落库');

        $detail = MiniappShareConfigService::savePageConfig('staff_detail', ['page_key' => 'staff_detail', 'priority' => 'fallback']);
        $this->assertSame('fallback', (string)$detail['priority'], 'detail 页必须支持切回 fallback');
        $this->assertSame('fallback', (string)$this->rawRecord('staff_detail')['priority'], 'detail 页 fallback 必须落库');
    }

    // 4) 权限依赖
    private function testPermissionDependencies(): void
    {
        $dependencies = AdminPermissionService::dependencies();

        $this->assertTrue(
            isset($dependencies['setting.web.web_setting/getWebsite']),
            'getWebsite 必须声明权限依赖'
        );
        $this->assertArrayContains(
            'setting.web.web_setting/getShareImages',
            $dependencies['setting.web.web_setting/getWebsite'] ?? [],
            'getWebsite 依赖必须包含 getShareImages'
        );
        $this->assertArrayContains(
            'setting.web.web_setting/getShareImages',
            $dependencies['setting.web.web_setting/setWebsite'] ?? [],
            'setWebsite 依赖必须包含 getShareImages'
        );
        $this->assertArrayContains(
            'setting.web.web_setting/setShareImages',
            $dependencies['setting.web.web_setting/setWebsite'] ?? [],
            'setWebsite 依赖必须包含 setShareImages'
        );
    }

    // ------------------------------------------------------------------ fixtures

    private function prepareSourceImage(): void
    {
        $dir = public_path() . 'uploads/share-images/_regression';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('测试源图目录创建失败');
        }

        $this->sourceAbsolute = $dir . '/src_' . $this->token . '.png';
        $this->sourceRelative = 'uploads/share-images/_regression/src_' . $this->token . '.png';

        $image = imagecreatetruecolor(900, 1200);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 60, 60));
        imagefilledrectangle($image, 450, 0, 899, 1199, (int)imagecolorallocate($image, 60, 120, 200));
        imagepng($image, $this->sourceAbsolute);
        imagedestroy($image);

        if (!is_file($this->sourceAbsolute)) {
            throw new RuntimeException('测试源图生成失败');
        }
    }

    private function snapshotConfig(array $pageKeys): void
    {
        foreach ($pageKeys as $pageKey) {
            $row = Db::name('config')
                ->where('type', MiniappShareConfigService::CONFIG_TYPE)
                ->where('name', $pageKey)
                ->find();
            $this->snapshots[$pageKey] = $row ?: null;
        }
    }

    private function rawRecord(string $pageKey): array
    {
        $value = Db::name('config')
            ->where('type', MiniappShareConfigService::CONFIG_TYPE)
            ->where('name', $pageKey)
            ->value('value');
        $decoded = json_decode((string)$value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function tempPath(string $prefix): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'share-test-' . $prefix . '-' . $this->token . '-' . count($this->tempFiles) . '.jpg';
        $this->tempFiles[] = $path;

        return $path;
    }

    private function trackRendered(string $relative): void
    {
        $relative = trim($relative);
        if ($relative !== '' && !in_array($relative, $this->renderedRelatives, true)) {
            $this->renderedRelatives[] = $relative;
        }
    }

    private function publicPath(string $relative): string
    {
        return public_path() . ltrim($relative, '/');
    }

    private function cleanup(): void
    {
        // 恢复 la_config 快照
        try {
            foreach ($this->snapshots as $pageKey => $row) {
                if ($row === null) {
                    Db::name('config')
                        ->where('type', MiniappShareConfigService::CONFIG_TYPE)
                        ->where('name', $pageKey)
                        ->delete();
                } else {
                    Db::name('config')->where('id', (int)$row['id'])->update(['value' => $row['value']]);
                }
            }
            $cache = new ConfigCache();
            foreach (array_keys($this->snapshots) as $pageKey) {
                $cache->deleteValue(MiniappShareConfigService::CONFIG_TYPE, $pageKey);
            }
            $cache->deleteValue(MiniappShareConfigService::CONFIG_TYPE);
            $cache->deleteTag();
        } catch (Throwable $e) {
            fwrite(STDERR, '配置快照恢复失败：' . $e->getMessage() . "\n");
        }

        // 删除成品图与临时文件
        foreach ($this->renderedRelatives as $relative) {
            $path = $this->publicPath($relative);
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        if ($this->sourceAbsolute !== '' && is_file($this->sourceAbsolute)) {
            @unlink($this->sourceAbsolute);
        }
        $sourceDir = public_path() . 'uploads/share-images/_regression';
        if (is_dir($sourceDir)) {
            @rmdir($sourceDir);
        }
    }

    // ------------------------------------------------------------------ asserts

    private function assertJpegFrame(string $path, int $frameW, int $frameH, string $label): void
    {
        $this->assertTrue(is_file($path), $label . ' 输出文件必须存在');
        $size = @getimagesize($path);
        $this->assertSame(IMAGETYPE_JPEG, (int)($size[2] ?? 0), $label . ' 输出必须为 JPG');
        $this->assertSame($frameW, (int)($size[0] ?? 0), $label . ' 输出宽度必须为 ' . $frameW);
        $this->assertSame($frameH, (int)($size[1] ?? 0), $label . ' 输出高度必须为 ' . $frameH);

        $image = @imagecreatefromjpeg($path);
        if ($image === false) {
            throw new RuntimeException($label . ' 成品图不可读取');
        }

        $corners = [
            [0, 0],
            [$frameW - 1, 0],
            [0, $frameH - 1],
            [$frameW - 1, $frameH - 1],
        ];
        foreach ($corners as [$x, $y]) {
            $rgb = imagecolorat($image, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $this->assertTrue(
                abs($r - 20) <= 8 && abs($g - 17) <= 8 && abs($b - 15) <= 8,
                $label . ' 四角留白必须为底色 #14110F，实际 (' . $r . ',' . $g . ',' . $b . ') @' . $x . ',' . $y
            );
        }
        imagedestroy($image);
    }

    private function assertImageSize(string $path, int $width, int $height, string $message): void
    {
        $size = @getimagesize($path);
        $this->assertSame($width, (int)($size[0] ?? 0), $message . '：宽必须为 ' . $width);
        $this->assertSame($height, (int)($size[1] ?? 0), $message . '：高必须为 ' . $height);
    }

    private function assertArrayContains(string $needle, array $haystack, string $message): void
    {
        $this->assertions++;
        if (!in_array($needle, $haystack, true)) {
            throw new RuntimeException($message . '，实际：' . implode(',', $haystack));
        }
    }

    private function assertSame($expected, $actual, string $message): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new RuntimeException($message . '，期望：' . var_export($expected, true) . '，实际：' . var_export($actual, true));
        }
    }

    private function assertTrue(bool $condition, string $message): void
    {
        $this->assertions++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private function assertFalse(bool $condition, string $message): void
    {
        $this->assertions++;
        if ($condition) {
            throw new RuntimeException($message);
        }
    }
}

try {
    (new MiniappShareConfigTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
