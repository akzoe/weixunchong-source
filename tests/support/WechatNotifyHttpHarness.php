<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';

echo WechatNotifyHandler::handle();
