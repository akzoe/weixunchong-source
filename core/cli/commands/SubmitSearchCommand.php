<?php
/**
 * search:submit — 批量向百度/头条提交最近订单寻宠专页 URL（每小时 cron）。
 *
 * 对应旧脚本：tasks/submit_search.php
 * 查询窗口：最近 24 小时内付款、尚未提交过的订单。
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SubmitSearchCommand extends WxcCommand
{
    protected static $defaultName = 'search:submit';
    protected static $defaultDescription = '向百度与头条提交最近 24 小时寻宠专页 URL（配置缺失时静默跳过）';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        require_once APP_ROOT . '/core/Database.php';
        require_once APP_ROOT . '/core/modules/SearchSubmission/SearchSubmitService.php';

        $stats = SearchSubmitService::submitDueOrders(50);

        $output->writeln(sprintf(
            '[SEARCH_SUBMIT] %s total=%d baidu_ok=%d toutiao_ok=%d skipped=%d',
            $this->timestamp(),
            $stats['total'],
            $stats['baidu_ok'],
            $stats['toutiao_ok'],
            $stats['skipped']
        ));
        return Command::SUCCESS;
    }
}
