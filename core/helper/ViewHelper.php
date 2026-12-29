<?php

/**
 * 视图层辅助工具 — PII 遮蔽 / 格式化
 *
 * HIGH-02 修复（2026-06-06）：统一 admin 列表视图的敏感信息遮蔽逻辑，
 * 防止肩窥风险。详情modal继续使用遮蔽值，完整PII仅存储于DB/后端日志。
 */
class ViewHelper
{
    /**
     * 遮蔽手机号：138****5678
     *
     * @param string $phone 原始手机号（预期11位中国手机号）
     * @return string 遮蔽后的手机号，少于11位直接返回原值
     */
    public static function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        if (strlen($phone) < 11) {
            return $phone;
        }
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }

    /**
     * 遮蔽 OpenID：oMbcT5wx...Ab3d
     *
     * @param string $openid 原始微信/支付宝 OpenID（典型28位）
     * @return string 遮蔽后的 OpenID，少于16位返回前8位+省略号
     */
    public static function maskOpenid(string $openid): string
    {
        $openid = trim($openid);
        $len = strlen($openid);
        if ($len < 16) {
            return substr($openid, 0, min(8, $len)) . '...';
        }
        return substr($openid, 0, 8) . '...' . substr($openid, -4);
    }
}
