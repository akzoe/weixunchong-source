<?php

declare(strict_types=1);

/**
 * 退款渠道适配 seam。
 *
 * 实现只处理渠道特有的标识、金额单位、回调地址、SDK 调用与结果归一化；
 * 审批不变量、状态迁移、重试与权益变更仍属于 RefundExecutionService。
 */
interface RefundGateway
{
    /**
     * @return array<string, mixed>
     */
    public function refund(RefundIntent $intent): array;
}
