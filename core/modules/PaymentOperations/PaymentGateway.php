<?php

require_once __DIR__ . '/CheckoutContext.php';

/**
 * 支付网关适配器接口
 *
 * 每个支付渠道（微信 JSAPI/H5/Native、支付宝）实现本接口，
 * 给定 CheckoutContext 产出前端调起所需的网关载荷，或错误描述。
 */
interface PaymentGateway
{
    /**
     * @return array{type:string,theme:string,gateway:array<string,mixed>,extraJs:array<int,string>}|array{error:string,status:int}
     */
    public function build(CheckoutContext $ctx): array;
}
