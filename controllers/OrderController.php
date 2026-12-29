<?php

require_once __DIR__ . '/../core/modules/AccountActions/AccountActionProjection.php';
require_once __DIR__ . '/../core/modules/OrderBenefits/OrderBenefitService.php';
require_once __DIR__ . '/../core/modules/OrderList/OrderListProjection.php';
require_once __DIR__ . '/../core/modules/OrderRecords/OrderFoundingChannel.php';
require_once __DIR__ . '/../core/modules/OrderRecords/OrderTimeline.php';
require_once __DIR__ . '/../core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../core/modules/AccountPage/AccountPageProjection.php';
require_once __DIR__ . '/../core/modules/PetMaterialRefund/PetMaterialRefund.php';
require_once __DIR__ . '/../core/modules/PetMaterialClues/PetMaterialClues.php';

class OrderController extends Controller
{


    public function detail(): Response
    {
        $openid = $this->requireAuthRedirect();
        if ($openid instanceof Response) {
            return $openid;
        }

        $orderNumber = $this->validatedOrderNumber();
        if (!$orderNumber) {
            return $this->redirect('/app/orders');
        }

        $petMaterial = new PetMaterialDelivery();
        $workspace = $petMaterial->loadOwnerWorkspace((string) $openid, $orderNumber);
        if (!empty($workspace['deliveries'])
            && ($workspace['deliveries'][0]['status'] ?? '') !== PetMaterialDelivery::AWAITING_PAYMENT) {
            return $this->managedOrder((string) $openid, $orderNumber, $workspace);
        }

        $orderRepo = new OrderRepository();
        $orderRow = $orderRepo->findDetailByOrderNumberAndOpenid($orderNumber, $openid);

        if (!$orderRow) {
            return $this->redirect('/app/public/404-cant-visit-others.html');
        }

        $normalized = AccountActionProjection::normalizeOrderSnapshot($orderRow);
        $payTimeStamp = $normalized['pay_time_stamp'];
        $vipDays = OrderTimeline::benefitDays((int) ($orderRow['vip_days'] ?? 0));

        // GET 请求只读：在内存使用规范化数据，不写库
        $orderRow['order_state'] = $normalized['order_state'];
        $orderRow['order_msg'] = $normalized['order_msg'];
        $orderRow['pay_time_stamp'] = $payTimeStamp;

        // Current paid deliveries use durable jobs and owner publication controls,
        // never historical time-derived benefit links.
        $managedDelivery = (($petMaterial->loadPaymentReturnProjection($orderNumber)['kind'] ?? '') === 'managed');
        if ($managedDelivery && $payTimeStamp > 0) {
            return $this->redirect('/app/public/404-cant-visit-others.html');
        }

        // 权益快照：用户在详情页即可看到"我买的素材做到哪了"
        $vipEndTime = $this->calcVipEndTime($payTimeStamp, $vipDays);
        $benefits = [];
        if ($payTimeStamp > 0) {
            $states = OrderBenefitService::calculateStates($payTimeStamp, $vipDays);
            $benefits = OrderBenefitService::buildBenefitsList(
                $states,
                $vipDays,
                $vipEndTime,
                $orderNumber,
                (string)($orderRow['pay_species'] ?? ''),
                OrderBenefitService::planKeyFromOrder($orderRow, $vipDays)
            );
        }

        $managedAftersalesHref = '';
        if ($managedDelivery) {
            foreach (($workspace['deliveries'] ?? []) as $delivery) {
                $token = trim((string) ($delivery['aftersales_token'] ?? ''));
                if ($token !== '') {
                    $managedAftersalesHref = '/app/delivery/aftersales?t=' . rawurlencode($token);
                    break;
                }
            }
        }

        return $this->view('pages/order/detail', [
            'pageTitle' => '订单详情 - 微寻宠',
            'noindex' => true,
            'orderNumber' => $orderNumber,
            'order' => $orderRow,
            'vipDays' => $vipDays,
            'payTimeStamp' => $payTimeStamp,
            'vipEndTime' => $vipEndTime,
            'foundingChannel' => OrderFoundingChannel::fromOrderRow($orderRow, $payTimeStamp),
            'benefits' => $benefits,
            'managedDelivery' => $managedDelivery,
            'managedAftersalesHref' => $managedAftersalesHref,
            'csrfToken' => CsrfProtection::getToken(),
            'extraJs'  => ['js/pages/order-detail.js'],
        ]);
    }

    /** @param array<string,mixed> $workspace */
    private function managedOrder(string $openid, string $orderNumber, array $workspace): Response
    {
        $workspace = AccountPageProjection::enrichMaterialWorkspace(
            $workspace,
            $openid,
            [new PetMaterialRefund(), 'ownerProjection'],
            [new PetMaterialClues(), 'listForOwner']
        );
        return $this->view('pages/account/materials', AccountPageProjection::materialWorkspaceViewData(
            $workspace,
            '/app/order?n=' . rawurlencode($orderNumber),
            [
                'pageTitle' => '订单详情 - 微寻宠',
                'isOrderDetail' => true,
                'orderNumber' => $orderNumber,
                'downloadFeedback' => $this->request->query('download', '') === 'failed' ? 'failed' : '',
            ]
        ))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function list(): Response
    {
        $openid = $this->requireAuthRedirect();
        if ($openid instanceof Response) {
            return $openid;
        }

        $rawStatus = (string) $this->request->query('status', '');
        if ($rawStatus !== '' && !OrderListProjection::acceptsStatus($rawStatus)) {
            return $this->redirect('/app/orders?status=all');
        }

        $activeStatus = $this->resolveActiveStatus();
        $cursor = (string) $this->request->query('cursor', '');
        $page = (new OrderListProjection(null, new PetMaterialDelivery()))->pageForOpenid($openid, $activeStatus, $cursor);

        return $this->view('pages/order/list', [
            'pageTitle' => '我的订单 - 微寻宠',
            'noindex' => true,
            'orders' => $page['orders'],
            'activeStatus' => $page['active_status'],
            'pagination' => $page['pagination'],
            'extraJs' => ['js/pages/order-list.js'],
        ]);
    }

    /** 验证并返回 order_number，无效返回 null */
    private function validatedOrderNumber(): ?string
    {
        $orderNumber = (string)($this->request->query('n') ?? $this->request->query('order_number') ?? '');
        return InputFilter::validateOrderNumber($orderNumber) ? $orderNumber : null;
    }

    /**
     * 解析订单列表 tab：?status= 优先，兼容旧 ?filter=pending_use|aftersales 与 ?pid=1|2|3。
     * P3 · 4 tab 行动语义：nav 显示 all/todo/in_use/finished；URL 仍接受细分值用于深链。
     */
    private function resolveActiveStatus(): string
    {
        $rawStatus = (string) $this->request->query('status', '');
        if (OrderListProjection::acceptsStatus($rawStatus)) {
            return $rawStatus;
        }
        if ($rawStatus !== '') {
            return 'all';
        }

        $rawFilter = (string) $this->request->query('filter', '');
        if ($rawFilter === 'pending_use' || $rawFilter === 'aftersales') {
            return $rawFilter;
        }

        $rawPid = max(0, min(3, intval($this->request->query('pid', 0))));
        $pidToStatus = [1 => 'pending_pay', 2 => 'in_use', 3 => 'finished'];
        return $pidToStatus[$rawPid] ?? 'all';
    }

    /**
     * POST /order/sync — 同步订单状态到数据库
     * 将 GET 页面中原有的写操作迁移至此 POST 端点
     */
    public function syncStatus(): Response
    {
        CsrfProtection::verifyOrDie();

        $openid = $this->requireAuthJson();
        if ($openid instanceof Response) { return $openid; }

        $orderNumber = InputFilter::post('order_number');
        if (!$orderNumber || !InputFilter::validateOrderNumber($orderNumber)) {
            return $this->json(['success' => false, 'msg' => '订单号无效']);
        }

        return $this->json(OrderBenefitService::syncOrderStatus($orderNumber, $openid));
    }

    /** 计算到期时间，含溢出保护 */
    private function calcVipEndTime(int $payTimeStamp, int $vipDays): string
    {
        if ($payTimeStamp <= 0) {
            return '';
        }
        $end = $payTimeStamp + $vipDays * 86400;
        // 溢出保护：若加法溢出则限制为 10 年后
        if ($end < $payTimeStamp) {
            $end = $payTimeStamp + 315360000;
        }
        return date('Y-m-d H:i', $end);
    }

}
