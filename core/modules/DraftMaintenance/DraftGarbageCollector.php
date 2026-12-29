<?php
/**
 * 草稿垃圾回收器 — 清理过期草稿，防止状态熵增长
 */

require_once dirname(__DIR__, 2) . '/Database.php';

class DraftGarbageCollector
{
    private const LOG_TAG = '[DraftGarbageCollector]';

    /** @return int 删除的记录数 */
    private static function run(): int
    {
        try {
            $db = Database::getInstance();

            $ttl = ConfigLoader::getTimeout('cleanup.draft_ttl_days', 7);
            $count = $db->deleteExpiredActiveDrafts($ttl);

            if ($count > 0) {
                Logger::channel('default')->info(self::LOG_TAG . " 清理了 {$count} 条过期草稿");
            }

            return (int)$count;
        } catch (Exception $e) {
            Logger::channel('default')->error(self::LOG_TAG . " run 异常: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * @param int $probability 触发概率 (1-100)
     * @return bool 是否执行了 GC
     */
    public static function maybeTrigger(int $probability = 1): bool
    {
        $probability = max(1, min(100, $probability));

        if (random_int(1, 100) <= $probability) {
            self::run();
            return true;
        }
        return false;
    }
}
