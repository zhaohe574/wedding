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
namespace app\common\service\wechat;


use EasyWeChat\Kernel\Exceptions\Exception;
use EasyWeChat\MiniApp\Application;


/**
 * 微信功能类
 * Class WeChatMnpService
 * @package app\common\service
 */
class WeChatMnpService
{

    protected $app;

    protected $config;

    public function __construct()
    {
        $this->config = $this->getConfig();
        $this->app = new Application($this->config);
    }


    /**
     * @notes 配置
     * @return array
     * @throws \Exception
     * @author 段誉
     * @date 2023/2/27 12:03
     */
    protected function getConfig()
    {
        $config = WeChatConfigService::getMnpConfig();
        if (empty($config['app_id']) || empty($config['secret'])) {
            throw new \Exception('请先设置小程序配置');
        }
        return $config;
    }


    /**
     * @notes 小程序-根据code获取微信信息
     * @param string $code
     * @return array
     * @throws Exception
     * @throws \EasyWeChat\Kernel\Exceptions\HttpException
     * @throws \EasyWeChat\Kernel\Exceptions\InvalidArgumentException
     * @throws \Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface
     * @author 段誉
     * @date 2023/2/27 11:03
     */
    public function getMnpResByCode(string $code)
    {
        $utils = $this->app->getUtils();
        $response = $utils->codeToSession($code);

        if (!isset($response['openid']) || empty($response['openid'])) {
            throw new Exception('获取openID失败');
        }

        return $response;
    }


    /**
     * @notes 获取手机号
     * @param string $code
     * @return \EasyWeChat\Kernel\HttpClient\Response|\Symfony\Contracts\HttpClient\ResponseInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface
     * @author 段誉
     * @date 2023/2/27 11:46
     */
    public function getUserPhoneNumber(string $code)
    {
        return $this->app->getClient()->postJson('wxa/business/getuserphonenumber', [
            'code' => $code,
        ]);
    }

    /**
     * @notes 获取小程序无限小程序码（wxa/getwxacodeunlimit）
     * @param string $scene
     * @param string $page
     * @param array $options
     * @return string 图片二进制流
     */
    public function getUnlimitedWxaCode(string $scene, string $page = '', array $options = []): string
    {
        $scene = trim($scene);
        if ($scene === '') {
            throw new \InvalidArgumentException('小程序码 scene 不能为空');
        }
        if (strlen($scene) > 32) {
            throw new \InvalidArgumentException('小程序码 scene 长度不能超过 32 个字符');
        }

        $envVersion = (string)($options['env_version'] ?? 'release');
        if (!in_array($envVersion, ['release', 'trial', 'develop'], true)) {
            $envVersion = 'release';
        }

        $payload = [
            'scene' => $scene,
            'check_path' => (bool)($options['check_path'] ?? false),
            'env_version' => $envVersion,
            'width' => max(280, min(1280, (int)($options['width'] ?? 430))),
            'auto_color' => (bool)($options['auto_color'] ?? false),
            'is_hyaline' => (bool)($options['is_hyaline'] ?? false),
        ];
        $page = trim($page);
        if ($page !== '') {
            $payload['page'] = ltrim($page, '/');
        }

        $response = $this->app->getClient()->postJson('wxa/getwxacodeunlimit', $payload);
        $raw = $response->getContent(false);
        $contentType = (string)($response->getHeaders(false)['content-type'][0] ?? '');

        if ($raw === '') {
            throw new \RuntimeException('获取小程序码失败：响应为空');
        }

        if (stripos($contentType, 'application/json') !== false || str_starts_with(ltrim($raw), '{')) {
            $decoded = json_decode($raw, true);
            throw new \RuntimeException(sprintf(
                '获取小程序码失败[%s]: %s',
                (string)($decoded['errcode'] ?? 'unknown'),
                (string)($decoded['errmsg'] ?? '未知错误')
            ));
        }

        if (!str_starts_with($raw, "\x89PNG") && !str_starts_with($raw, "\xFF\xD8\xFF")) {
            throw new \RuntimeException('获取小程序码失败：返回非图片内容');
        }

        return $raw;
    }

    /**
     * @notes 发送小程序订阅消息
     * @param string $openid
     * @param string $templateId
     * @param array $data
     * @param string $page
     * @param string $state
     * @return array
     */
    public function sendSubscribeMessage(string $openid, string $templateId, array $data, string $page = '', string $state = 'formal'): array
    {
        $payload = [
            'touser' => $openid,
            'template_id' => $templateId,
            'data' => $data,
            'miniprogram_state' => $state ?: 'formal',
            'lang' => 'zh_CN',
        ];
        if (!empty($page)) {
            $payload['page'] = ltrim($page, '/');
        }

        $response = $this->app->getClient()->postJson('cgi-bin/message/subscribe/send', $payload);
        return $response->toArray(false);
    }

}

