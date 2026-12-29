<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/AfterSalesIntake/AfterSalesIntake.php';

final class AfterSalesIntakeTest extends TestCase
{
    public function testTransactionBeginFailureReturnsRecoverableFailure(): void
    {
        $oversizedDescription = 'BEGIN_FAILURE_VALUE_' . str_repeat('D', 250000);
        $db = new class extends RecordingFakeDatabase {
            public function beginTransaction()
            {
                $this->calls[] = 'begin';
                throw new RuntimeException('simulated begin failure');
            }
        };

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174400abcdef12',
            'openid_begin_failure',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => $oversizedDescription,
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::FAILED, $result->outcome());
        self::assertSame('申请失败，请稍后重试', $result->message());
        self::assertSame(10000, mb_strlen($result->formValues()['description'], 'UTF-8'));
        self::assertStringStartsWith('BEGIN_FAILURE_VALUE_', $result->formValues()['description']);
        self::assertSame(['begin'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
        self::assertFalse($db->inTransaction());
    }

    public function testRollbackFailureStillReturnsRecoverableFailureWithoutWritesOrCommit(): void
    {
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_rollback_failure', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 55,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function rollback()
            {
                $this->calls[] = 'rollback';
                throw new RuntimeException('simulated rollback failure');
            }
        };

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174430abcdef12',
            'openid_rollback_failure',
            [
                'issue_types' => [],
                'phone' => '13800138000',
                'description' => '校验失败后的回滚故障也必须覆盖原结果',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::FAILED, $result->outcome());
        self::assertSame('申请失败，请稍后重试', $result->message());
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
        self::assertNotContains('commit', $db->calls);
    }

    public function testRollbackFailureIsLoggedWithRollBackContext(): void
    {
        $logDir = sys_get_temp_dir() . '/aftersales-log-' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $db = new class(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'openid_rollback_log', 'username' => 'Active User'];
                }
                if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                    return [
                        'id' => 56,
                        'aftersales_state' => AftersalesState::NOT_APPLIED,
                        'pay_plan' => '99.00',
                        'trade_state' => 'SUCCESS',
                        'pay_time_stamp' => 1,
                    ];
                }
                return null;
            }) extends RecordingFakeDatabase {
                public function rollback()
                {
                    $this->calls[] = 'rollback';
                    throw new RuntimeException('simulated rollback failure');
                }
            };

            (new AfterSalesIntake($db))->submit(
                '20260721174440abcdef12',
                'openid_rollback_log',
                [
                    'issue_types' => [],
                    'phone' => '13800138000',
                    'description' => '触发回滚失败日志',
                    'request_type' => '尽快与我联系',
                    'request_amount' => '',
                ]
            );

            $log = (string) file_get_contents($logDir . '/refund.log');
            self::assertStringContainsString('[AfterSalesIntake::rollBack] simulated rollback failure', $log);
        } finally {
            foreach (glob($logDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($logDir);
        }
    }

    public function testSubmitReturnsAlreadyAppliedInsideTransaction(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_applied_submit', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 57,
                    'aftersales_state' => AftersalesState::APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174600abcdef12',
            'openid_applied_submit',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => '已申请过的订单再次提交',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ALREADY_APPLIED, $result->outcome());
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
    }

    public function testDefaultRequestTypesUsedWhenConfigOmitsThem(): void
    {
        $dir = sys_get_temp_dir() . '/aftersales-config-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents(
            $dir . '/aftersales.php',
            "<?php return ['issue_types' => ['信息填写错误'], 'max_issue_selection' => 10];"
        );
        ConfigLoader::init($dir);
        ConfigLoader::clear();
        try {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'openid_default_req', 'username' => 'Active User'];
                }
                if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                    return [
                        'id' => 58,
                        'aftersales_state' => AftersalesState::NOT_APPLIED,
                        'pay_plan' => '99.00',
                        'trade_state' => 'SUCCESS',
                        'pay_time_stamp' => 1,
                    ];
                }
                if (strpos($sql, 'FROM wx_voucher') !== false) {
                    return [
                        'id' => 58,
                        'voucher_code' => 'AFTERDEF01',
                        'user_phone' => '',
                        'price' => '99.00',
                    ];
                }
                return null;
            });

            $result = (new AfterSalesIntake($db))->submit(
                '20260721174610abcdef12',
                'openid_default_req',
                [
                    'issue_types' => ['信息填写错误'],
                    'phone' => '13800138000',
                    'description' => '配置缺失时使用内置诉求白名单',
                    'request_type' => '全额退款',
                    'request_amount' => '',
                ]
            );

            self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        } finally {
            ConfigLoader::init();
            ConfigLoader::clear();
            @unlink($dir . '/aftersales.php');
            @rmdir($dir);
        }
    }

    public function testConfiguredRequestTypesAreHonored(): void
    {
        $dir = sys_get_temp_dir() . '/aftersales-config-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents(
            $dir . '/aftersales.php',
            "<?php return ['issue_types' => ['信息填写错误'], 'request_types' => ['自定义诉求'], 'max_issue_selection' => 10];"
        );
        ConfigLoader::init($dir);
        ConfigLoader::clear();
        try {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'openid_custom_req', 'username' => 'Active User'];
                }
                if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                    return [
                        'id' => 59,
                        'aftersales_state' => AftersalesState::NOT_APPLIED,
                        'pay_plan' => '99.00',
                        'trade_state' => 'SUCCESS',
                        'pay_time_stamp' => 1,
                    ];
                }
                if (strpos($sql, 'FROM wx_voucher') !== false) {
                    return [
                        'id' => 59,
                        'voucher_code' => 'AFTERCUS01',
                        'user_phone' => '',
                        'price' => '99.00',
                    ];
                }
                return null;
            });

            $result = (new AfterSalesIntake($db))->submit(
                '20260721174620abcdef12',
                'openid_custom_req',
                [
                    'issue_types' => ['信息填写错误'],
                    'phone' => '13800138000',
                    'description' => '配置化诉求类型必须被尊重',
                    'request_type' => '自定义诉求',
                    'request_amount' => '',
                ]
            );

            // 配置化的诉求类型必须通过校验（随后才在退款环节失败），
            // 而不是被内置白名单拒绝为“无效的售后诉求类型”。
            self::assertNotSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
            self::assertArrayNotHasKey('request_type', $result->fieldErrors());
        } finally {
            ConfigLoader::init();
            ConfigLoader::clear();
            @unlink($dir . '/aftersales.php');
            @rmdir($dir);
        }
    }

    public function testNonNumericMaxIssueSelectionConfigIsCoercedToZero(): void
    {
        $dir = sys_get_temp_dir() . '/aftersales-config-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents(
            $dir . '/aftersales.php',
            "<?php return ['issue_types' => ['信息填写错误'], 'request_types' => ['尽快与我联系'], 'max_issue_selection' => 'abc'];"
        );
        ConfigLoader::init($dir);
        ConfigLoader::clear();
        try {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'openid_maxsel_abc', 'username' => 'Active User'];
                }
                if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                    return [
                        'id' => 60,
                        'aftersales_state' => AftersalesState::NOT_APPLIED,
                        'pay_plan' => '99.00',
                        'trade_state' => 'SUCCESS',
                        'pay_time_stamp' => 1,
                    ];
                }
                return null;
            });

            $result = (new AfterSalesIntake($db))->submit(
                '20260721174630abcdef12',
                'openid_maxsel_abc',
                [
                    'issue_types' => ['信息填写错误'],
                    'phone' => '13800138000',
                    'description' => '非法上限配置按 0 处理',
                    'request_type' => '尽快与我联系',
                    'request_amount' => '',
                ]
            );

            self::assertSame('问题类型选择过多', $result->fieldErrors()['issue_types'] ?? null);
        } finally {
            ConfigLoader::init();
            ConfigLoader::clear();
            @unlink($dir . '/aftersales.php');
            @rmdir($dir);
        }
    }

    public function testMissingMaxIssueSelectionConfigDefaultsToTen(): void
    {
        $dir = sys_get_temp_dir() . '/aftersales-config-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents(
            $dir . '/aftersales.php',
            "<?php return ['issue_types' => ['信息填写错误','素材生成过慢','效果不符合预期','重复下单','其他问题','类型六','类型七','类型八','类型九','类型十'], 'request_types' => ['尽快与我联系']];"
        );
        ConfigLoader::init($dir);
        ConfigLoader::clear();
        try {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'openid_maxsel_default', 'username' => 'Active User'];
                }
                if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                    return [
                        'id' => 61,
                        'aftersales_state' => AftersalesState::NOT_APPLIED,
                        'pay_plan' => '99.00',
                        'trade_state' => 'SUCCESS',
                        'pay_time_stamp' => 1,
                    ];
                }
                return null;
            });

            $result = (new AfterSalesIntake($db))->submit(
                '20260721174640abcdef12',
                'openid_maxsel_default',
                [
                    'issue_types' => ['信息填写错误','素材生成过慢','效果不符合预期','重复下单','其他问题','类型六','类型七','类型八','类型九','类型十'],
                    'phone' => '13800138000',
                    'description' => '配置缺失上限时按默认 10 项放行',
                    'request_type' => '尽快与我联系',
                    'request_amount' => '',
                ]
            );

            // 默认上限 10：恰好 10 项必须通过；?? 10 → ?? 9 的变异会在此失败。
            self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        } finally {
            ConfigLoader::init();
            ConfigLoader::clear();
            @unlink($dir . '/aftersales.php');
            @rmdir($dir);
        }
    }

    public function testInspectReturnsReadyForOwnedPaidOrder(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 40,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->inspect(
            '20260721174500abcdef12',
            'openid_ready'
        );

        self::assertSame(AfterSalesIntakeResult::READY, $result->outcome());
        self::assertSame(40, $result->order()['id']);
        self::assertSame('99.00', $result->order()['pay_plan']);
        self::assertSame([], $db->calls);
    }

    public function testInspectRejectsMalformedOrderBeforeRepositoryLookup(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            throw new RuntimeException('repository lookup must not run for malformed order number');
        });

        $result = (new AfterSalesIntake($db))->inspect('not-an-order', 'openid_invalid');

        self::assertSame(AfterSalesIntakeResult::INVALID_ORDER, $result->outcome());
        self::assertSame('订单号格式无效', $result->message());
        self::assertSame([], $result->order());
    }

    public function testInspectReturnsNotFoundForUnownedOrder(): void
    {
        $result = (new AfterSalesIntake(new RecordingFakeDatabase(null)))->inspect(
            '20260721174530abcdef12',
            'openid_unowned'
        );

        self::assertSame(AfterSalesIntakeResult::NOT_FOUND, $result->outcome());
        self::assertSame('订单不存在或不属于您', $result->message());
        self::assertSame([], $result->order());
    }

    public function testInspectReturnsAlreadyAppliedBeforeRenderingForm(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 45,
            'aftersales_state' => AftersalesState::APPLIED,
            'pay_plan' => '99.00',
            'trade_state' => 'SUCCESS',
            'pay_time_stamp' => 1,
        ]);

        $result = (new AfterSalesIntake($db))->inspect(
            '20260721174540abcdef12',
            'openid_applied'
        );

        self::assertSame(AfterSalesIntakeResult::ALREADY_APPLIED, $result->outcome());
        self::assertNull($result->message());
        self::assertSame(45, $result->order()['id']);
    }

    public function testInspectReturnsUnpaidWhenPaymentIsNotProven(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 46,
            'aftersales_state' => AftersalesState::NOT_APPLIED,
            'pay_plan' => '99.00',
            'trade_state' => 'NOTPAY',
            'pay_time_stamp' => 0,
        ]);

        $result = (new AfterSalesIntake($db))->inspect(
            '20260721174550abcdef12',
            'openid_unpaid'
        );

        self::assertSame(AfterSalesIntakeResult::UNPAID, $result->outcome());
        self::assertSame('订单尚未支付，无法申请售后', $result->message());
        self::assertSame(46, $result->order()['id']);
    }

    public function testContactRequestCommitsAftersalesWithoutRefundRequest(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_contact', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 41,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174600abcdef12',
            'openid_contact',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => '请尽快联系我处理这个问题',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        self::assertSame(['begin', 'update:wx_submitted_info', 'commit'], $db->calls);
        self::assertCount(1, $db->updates);
        self::assertSame('尽快与我联系', $db->updates[0]['data']['aftersales_request']);
        self::assertNull($db->updates[0]['data']['aftersales_partial_amount']);
        self::assertSame([], $db->inserts);
    }

    public function testRawDescriptionOverLimitIsRejectedWithoutSilentTruncation(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_long_description', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 54,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174630abcdef12',
            'openid_long_description',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => str_repeat('D', 2001),
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('问题描述过长（最多2000字）', $result->message());
        self::assertSame(['description' => '问题描述过长（最多2000字）'], $result->fieldErrors());
        self::assertSame(2001, mb_strlen($result->formValues()['description'], 'UTF-8'));
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
    }

    public function testFullRefundCommitsAftersalesAndPendingRefundTogether(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_full', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 42,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 52,
                    'voucher_code' => 'AFTERFULL01',
                    'user_phone' => '',
                    'price' => '99.00',
                ];
            }
            return null;
        });

        $logDir = sys_get_temp_dir() . '/aftersales-log-' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $result = (new AfterSalesIntake($db))->submit(
                '20260721174700abcdef12',
                'openid_full',
                [
                    'issue_types' => ['重复下单'],
                    'phone' => '13800138000',
                    'description' => '重复下单，请处理退款',
                    'request_type' => '全额退款',
                    'request_amount' => '',
                ]
            );

            self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
            $log = (string) file_get_contents($logDir . '/refund.log');
            self::assertStringContainsString('[AfterSalesIntake::submit] voucher=AFT******** amount=99', $log);
        } finally {
            foreach (glob($logDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($logDir);
        }

        self::assertSame(
            ['begin', 'update:wx_submitted_info', 'insert:wx_refund_requests', 'commit'],
            $db->calls
        );
        self::assertCount(1, $db->inserts);
        self::assertSame(99.0, $db->inserts[0]['data']['refund_amount']);
        self::assertSame('pending', $db->inserts[0]['data']['status']);
        self::assertSame('13800138000', $db->inserts[0]['data']['user_phone']);
    }

    public function testPartialRefundCommitsRoundedAmountToOrderAndRefundRequest(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_partial', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 43,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 53,
                    'voucher_code' => 'AFTERPART01',
                    'user_phone' => '13900139000',
                    'price' => '99.00',
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174800abcdef12',
            'openid_partial',
            [
                'issue_types' => ['效果不符合预期'],
                'phone' => '13800138000',
                'description' => '申请部分退款并统一金额口径',
                'request_type' => '部分退款',
                'request_amount' => '12.999',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        self::assertSame(
            ['begin', 'update:wx_submitted_info', 'insert:wx_refund_requests', 'commit'],
            $db->calls
        );
        self::assertSame(13.0, $db->updates[0]['data']['aftersales_partial_amount']);
        self::assertSame(13.0, $db->inserts[0]['data']['refund_amount']);
    }

    public function testPartialRefundAbovePaidAmountRollsBackWithoutWriting(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_boundary', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 44,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721174900abcdef12',
            'openid_boundary',
            [
                'issue_types' => ['重复下单'],
                'phone' => '13800138000',
                'description' => '金额超过实付上限',
                'request_type' => '部分退款',
                'request_amount' => '99.006',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('部分退款金额不能超过支付金额', $result->message());
        self::assertSame('99.006', $result->formValues()['request_amount']);
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    /** @dataProvider invalidPartialRefundAmounts */
    public function testPartialRefundRejectsInvalidAmountMatrix(string $rawAmount, string $message): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_invalid_amount', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 50,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175300abcdef12',
            'openid_invalid_amount',
            [
                'issue_types' => ['效果不符合预期'],
                'phone' => '13800138000',
                'description' => '部分退款金额边界验证',
                'request_type' => '部分退款',
                'request_amount' => $rawAmount,
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame($message, $result->message());
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function invalidPartialRefundAmounts(): array
    {
        return [
            'empty' => ['', '请输入有效的部分退款金额'],
            'not numeric' => ['abc', '请输入有效的部分退款金额'],
            'zero' => ['0', '退款金额必须大于 0'],
            'rounds to zero' => ['0.004', '退款金额必须大于 0'],
            'above paid' => ['99.01', '部分退款金额不能超过支付金额'],
        ];
    }

    public function testIssueTypesAreSanitizedDeduplicatedInSubmittedOrder(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_issues', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 51,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175400abcdef12',
            'openid_issues',
            [
                'issue_types' => [' 信息填写错误 ', '信息填写错误', '重复下单'],
                'phone' => '13800138000',
                'description' => '问题类型保持原选择顺序',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        self::assertSame(['信息填写错误', '重复下单'], $result->formValues()['issue_types']);
        self::assertSame('信息填写错误,重复下单', $db->updates[0]['data']['aftersales_issue_type']);
    }

    public function testUnknownIssueTypeIsRejectedBeforeAnyWrite(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_invalid_issue', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 52,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175500abcdef12',
            'openid_invalid_issue',
            [
                'issue_types' => ['恶意注入类型'],
                'phone' => '13800138000',
                'description' => '问题类型必须来自配置白名单',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('无效的问题类型', $result->message());
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
    }

    public function testBlockingRefundRollsBackAftersalesUpdate(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_duplicate', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 47,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 57,
                    'voucher_code' => 'AFTERDUP01',
                    'user_phone' => '13800138000',
                    'price' => '99.00',
                ];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return ['id' => 67, 'status' => 'pending', 'refund_no' => null];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175000abcdef12',
            'openid_duplicate',
            [
                'issue_types' => ['重复下单'],
                'phone' => '13800138000',
                'description' => '已有退款单不得重复申请',
                'request_type' => '全额退款',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::DUPLICATE_REFUND, $result->outcome());
        self::assertSame('已有退款单，请勿重复申请', $result->message());
        self::assertSame(['begin', 'update:wx_submitted_info', 'rollback'], $db->calls);
        self::assertSame([], $db->inserts);
        self::assertNotContains('commit', $db->calls);
    }

    public function testLockedRefundReadFailureRollsBackWithoutInsert(): void
    {
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_lock_failure', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 53,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 63,
                    'voucher_code' => 'AFTERLOCK01',
                    'user_phone' => '13800138000',
                    'price' => '99.00',
                ];
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function getRowStrict($sql, $params = [])
            {
                if (strpos((string) $sql, 'FROM wx_refund_requests') !== false) {
                    throw new RuntimeException('simulated locked blocker read failure');
                }
                return parent::getRowStrict($sql, $params);
            }
        };

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175600abcdef12',
            'openid_lock_failure',
            [
                'issue_types' => ['重复下单'],
                'phone' => '13800138000',
                'description' => '锁定读取失败不得误判为无退款阻断',
                'request_type' => '全额退款',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::FAILED, $result->outcome());
        self::assertSame('申请失败，请稍后重试', $result->message());
        self::assertSame(['begin', 'update:wx_submitted_info', 'rollback'], $db->calls);
        self::assertSame([], $db->inserts);
        self::assertNotContains('commit', $db->calls);
    }

    public function testRefundInsertFailureRollsBackAndReturnsRecoverableFailure(): void
    {
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_insert_failure', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 48,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 58,
                    'voucher_code' => 'AFTERFAIL01',
                    'user_phone' => '13800138000',
                    'price' => '99.00',
                ];
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                throw new RuntimeException('simulated refund insert failure');
            }
        };

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175100abcdef12',
            'openid_insert_failure',
            [
                'issue_types' => ['效果不符合预期'],
                'phone' => '13800138000',
                'description' => '退款单写入故障应回滚',
                'request_type' => '全额退款',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::FAILED, $result->outcome());
        self::assertSame('申请失败，请稍后重试', $result->message());
        self::assertSame(['begin', 'update:wx_submitted_info', 'rollback'], $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testOptimisticOrderUpdateFailureRollsBackBeforeRefundLookup(): void
    {
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_raced', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 49,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            throw new RuntimeException('refund lookup must not run after optimistic update loses');
        }) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return 0;
            }
        };

        $result = (new AfterSalesIntake($db))->submit(
            '20260721175200abcdef12',
            'openid_raced',
            [
                'issue_types' => ['重复下单'],
                'phone' => '13800138000',
                'description' => '并发提交只允许一个请求成功',
                'request_type' => '全额退款',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ALREADY_APPLIED, $result->outcome());
        self::assertSame('订单不存在、无权操作或已申请售后', $result->message());
        self::assertSame(['begin', 'update:wx_submitted_info', 'rollback'], $db->calls);
        self::assertSame([], $db->inserts);
        self::assertNotContains('commit', $db->calls);
    }

    public function testPartialRefundFloatingPointPrecisionBoundary(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_float_boundary', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 60,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.99',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 70,
                    'voucher_code' => 'AFTERFLOAT01',
                    'user_phone' => '13800138000',
                    'price' => '99.99',
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180000abcdef12',
            'openid_float_boundary',
            [
                'issue_types' => ['效果不符合预期'],
                'phone' => '13800138000',
                'description' => '浮点数精度边界测试',
                'request_type' => '部分退款',
                'request_amount' => '99.999',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('部分退款金额不能超过支付金额', $result->message());
        self::assertSame(['begin', 'rollback'], $db->calls);
    }

    public function testPartialRefundExactBoundaryAmountAccepted(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_exact_boundary', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 61,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.99',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 71,
                    'voucher_code' => 'AFTEREXACT01',
                    'user_phone' => '13800138000',
                    'price' => '99.99',
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180100abcdef12',
            'openid_exact_boundary',
            [
                'issue_types' => ['效果不符合预期'],
                'phone' => '13800138000',
                'description' => '精确边界金额测试',
                'request_type' => '部分退款',
                'request_amount' => '99.99',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        self::assertSame(99.99, $db->inserts[0]['data']['refund_amount']);
    }

    public function testEmptyPhoneStringIsRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_empty_phone', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 62,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180200abcdef12',
            'openid_empty_phone',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '',
                'description' => '空电话号码测试',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('请填写联系电话', $result->message());
        self::assertSame(['phone' => '请填写联系电话'], $result->fieldErrors());
    }

    public function testEmptyDescriptionStringIsRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_empty_desc', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 63,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180300abcdef12',
            'openid_empty_desc',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => '',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('请填写问题描述', $result->message());
        self::assertSame(['description' => '请填写问题描述'], $result->fieldErrors());
    }

    public function testEmptyIssueTypesArrayIsRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_empty_issues', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 64,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180400abcdef12',
            'openid_empty_issues',
            [
                'issue_types' => [],
                'phone' => '13800138000',
                'description' => '空问题类型测试',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('请选择问题类型', $result->message());
        self::assertSame(['issue_types' => '请选择问题类型'], $result->fieldErrors());
    }

    public function testEmptyRequestTypeStringIsRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_empty_request', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 65,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180500abcdef12',
            'openid_empty_request',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => '空售后诉求测试',
                'request_type' => '',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('请选择售后诉求', $result->message());
        self::assertSame(['request_type' => '请选择售后诉求'], $result->fieldErrors());
    }

    public function testDescriptionLengthExactly2000Accepted(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_desc_2000', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 66,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180600abcdef12',
            'openid_desc_2000',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => str_repeat('测', 2000),
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
    }

    public function testNullOrderFieldsHandledGracefully(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_null_fields', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 67,
                    'aftersales_state' => null,
                    'pay_plan' => null,
                    'trade_state' => null,
                    'pay_time_stamp' => null,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->inspect(
            '20260721180700abcdef12',
            'openid_null_fields'
        );

        self::assertSame(AfterSalesIntakeResult::UNPAID, $result->outcome());
        self::assertSame('订单尚未支付，无法申请售后', $result->message());
    }

    public function testVerySmallPartialRefundAmount(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_small_amount', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 68,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 72,
                    'voucher_code' => 'AFTERSMALL01',
                    'user_phone' => '13800138000',
                    'price' => '99.00',
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180800abcdef12',
            'openid_small_amount',
            [
                'issue_types' => ['效果不符合预期'],
                'phone' => '13800138000',
                'description' => '极小金额测试',
                'request_type' => '部分退款',
                'request_amount' => '0.01',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        self::assertSame(0.01, $db->inserts[0]['data']['refund_amount']);
    }

    public function testSubmitLocksOrderSnapshotForUpdateInsideTransaction(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_lock', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 80,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721180900abcdef12',
            'openid_lock',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => '请尽快联系我',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        $orderReads = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_submitted_info') !== false;
        }));
        self::assertCount(1, $orderReads);
        self::assertStringContainsString('FOR UPDATE', $orderReads[0]['sql'], 'submit 必须在事务内对订单快照加行锁');
    }

    public function testIssueTypeSelectionAtMaxBoundaryIsAccepted(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_maxsel', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 81,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $maxSelection = (int) (ConfigLoader::load('aftersales')['max_issue_selection'] ?? 10);
        $result = (new AfterSalesIntake($db))->submit(
            '20260721181000abcdef12',
            'openid_maxsel',
            [
                'issue_types' => array_fill(0, $maxSelection, '信息填写错误'),
                'phone' => '13800138000',
                'description' => '刚好到达上限的问题类型数量',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::ACCEPTED, $result->outcome());
        self::assertSame(['begin', 'update:wx_submitted_info', 'commit'], $db->calls);
    }

    public function testIssueTypeSelectionAboveMaxIsRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_oversel', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 82,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '99.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            return null;
        });

        $maxSelection = (int) (ConfigLoader::load('aftersales')['max_issue_selection'] ?? 10);
        $result = (new AfterSalesIntake($db))->submit(
            '20260721181100abcdef12',
            'openid_oversel',
            [
                'issue_types' => array_fill(0, $maxSelection + 1, '信息填写错误'),
                'phone' => '13800138000',
                'description' => '超过上限的问题类型数量',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('问题类型选择过多', $result->fieldErrors()['issue_types']);
        self::assertSame([], $db->updates);
    }

    public function testInspectRejectsManagedDeliveryWithoutMarkingApplied(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 91,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '138.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['status' => PetMaterialDelivery::READY_PRIVATE];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->inspect('20260721190000abcdef12', 'openid_managed');

        self::assertSame(AfterSalesIntakeResult::MANAGED_DELIVERY, $result->outcome());
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    public function testSubmitRejectsManagedContactRequestWithoutWriting(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'openid_managed', 'username' => 'Active User'];
            }
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [
                    'id' => 92,
                    'aftersales_state' => AftersalesState::NOT_APPLIED,
                    'pay_plan' => '138.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['status' => PetMaterialDelivery::GENERATING];
            }
            return null;
        });

        $result = (new AfterSalesIntake($db))->submit(
            '20260721190000abcdef12',
            'openid_managed',
            [
                'issue_types' => ['信息填写错误'],
                'phone' => '13800138000',
                'description' => '托管单不得写入历史售后',
                'request_type' => '尽快与我联系',
                'request_amount' => '',
            ]
        );

        self::assertSame(AfterSalesIntakeResult::MANAGED_DELIVERY, $result->outcome());
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }
}
