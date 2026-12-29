<?php
/**
 * search:status — 搜索引擎收录可见性诊断（Wave 4 W4-2）
 *
 * 输出：
 *   1. 近 7 天 search_submitted_at 提交量按日聚合
 *   2. 抽样 N 条已提交 URL，curl 自身可达性（HTTP 200 = 健康）
 *
 * 不抓百度搜索结果（site: 查询有反爬 + 需 cookie），仅做 URL 自身健康抽查——
 * 这是"被收录"的最低门槛：URL 自己 404 就别谈收录了。
 *
 * 用法：
 *   ./bin/console search:status              # 默认抽样 10 条
 *   ./bin/console search:status --sample=20  # 自定义抽样数
 *
 * 退出码：0 = 全部 URL 可达；1 = 有 URL 不可达（数据治理告警）
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SearchStatusCommand extends WxcCommand
{
    protected static $defaultName = 'search:status';
    protected static $defaultDescription = '搜索引擎收录可见性诊断（提交量 + URL 健康抽查）';

    protected function configure(): void
    {
        $this->addOption('sample', null, InputOption::VALUE_REQUIRED, '抽样 URL 数量', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        require_once APP_ROOT . '/core/modules/OrderRecords/OrderRepository.php';

        $sample = max(1, min(50, (int) $input->getOption('sample')));
        $orders = new OrderRepository();

        $output->writeln('<info>[search:status]</info> ' . $this->timestamp());
        $output->writeln('');
        $output->writeln('<comment>近 7 天提交量（按 search_submitted_at 聚合）</comment>');

        try {
            $rows = $orders->countSearchSubmittedByDay(7);
        } catch (Exception $e) {
            $output->writeln('<error>查询失败：' . $e->getMessage() . '</error>');
            $output->writeln('<comment>提示：可能 wx_submitted_info.search_submitted_at 列尚未建立，跑迁移：</comment>');
            $output->writeln('  php database/run_migration.php');
            return Command::FAILURE;
        }

        if (empty($rows)) {
            $output->writeln('<comment>  （近 7 天无提交记录）</comment>');
        } else {
            $total = 0;
            foreach ($rows as $r) {
                $output->writeln(sprintf('  %s  %4d 条', $r['day'], (int) $r['cnt']));
                $total += (int) $r['cnt'];
            }
            $output->writeln(sprintf('  ----------  -------'));
            $output->writeln(sprintf('  合计       %4d 条', $total));
        }

        // 2. 抽样 URL 健康抽查
        $output->writeln('');
        $output->writeln(sprintf('<comment>抽样 %d 条已提交 URL — 自身可达性</comment>', $sample));

        $samples = $orders->sampleRecentSearchSubmittedOrderNumbers($sample);

        if (empty($samples)) {
            $output->writeln('<comment>  （无可抽样数据，跳过）</comment>');
            return Command::SUCCESS;
        }

        $hit = 0;
        $miss = 0;
        $missDetails = [];

        foreach ($samples as $s) {
            $orderNumber = $s['order_number'] ?? '';
            if ($orderNumber === '') {
                continue;
            }
            $url = 'https://www.weixunchong.com/page/' . $orderNumber . '.html';
            $code = $this->headStatus($url);

            if ($code === 200) {
                $hit++;
                $output->writeln(sprintf('  <info>200</info>  %s', $url));
            } else {
                $miss++;
                $missDetails[] = ['url' => $url, 'code' => $code];
                $output->writeln(sprintf('  <error>%-3d</error>  %s', $code, $url));
            }
        }

        $output->writeln('');
        $output->writeln(sprintf(
            '<info>结果：%d/%d 可达（%.0f%%）</info>',
            $hit,
            $hit + $miss,
            $hit + $miss > 0 ? ($hit * 100.0 / ($hit + $miss)) : 0
        ));

        return $miss > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * curl HEAD 请求获取 HTTP 状态码。失败返回 0。
     */
    private function headStatus(string $url): int
    {
        $ch = curl_init();
        if ($ch === false) {
            return 0;
        }
        try {
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_NOBODY, true);  // HEAD
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_USERAGENT, 'wxc-search-status/1.0');
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            return $code;
        } finally {
            curl_close($ch);
        }
    }
}
