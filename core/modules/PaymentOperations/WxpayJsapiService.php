<?php
/**
 * 微信 JSAPI 支付 caller interface。
 *
 * provider transport、签名与 XML 处理均隐藏在 Internal。
 */
class WxpayJsapiService
{
    private static $instance = null;

    /** @var object */
    private $provider;

    private function __construct()
    {
        require_once __DIR__ . '/Internal/WxpayJsapiProvider.php';
        $this->provider = new WxpayJsapiProvider();
    }

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function createJsBizPackage($openid, $totalFee, $outTradeNo, $orderName, $notifyUrl, $timestamp): array
    {
        return $this->provider->createJsBizPackage(
            $openid,
            $totalFee,
            $outTradeNo,
            $orderName,
            $notifyUrl,
            $timestamp
        );
    }

    public function getDefaultNotifyUrl(): string
    {
        require_once __DIR__ . '/../../Config.php';
        return Config::getWxpayNotifyUrl();
    }

    public function setPhone($phone): self
    {
        $this->provider->setPhone($phone);
        return $this;
    }

    public function setAutoUse($autoUse): self
    {
        $this->provider->setAutoUse($autoUse);
        return $this;
    }

    public function setSpecies($species): self
    {
        $this->provider->setSpecies($species);
        return $this;
    }

    public function setDraftId($draftId): self
    {
        $this->provider->setDraftId($draftId);
        return $this;
    }

    private function __clone()
    {
    }

    public function __wakeup(): void
    {
    }
}
