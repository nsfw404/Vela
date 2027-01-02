<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';

/**
 * SEO 收录检查与自动重提。
 * 每日：GSC 检查一批 URL → 未收录的通过 IndexNow 重提 → 必要时重新提交 GSC 站点地图。
 */
final class Vela_SEO_Checker {

    const CRON = 'vela_seo_index_check';

    public function __construct() {
        add_action(self::CRON, [$this, 'run_daily']);
    }

    public static function settings() {
        return wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
    }

    public static function schedule() {
        $s = self::settings();
        if ((class_exists('Vela_Features') && !Vela_Features::on('search_services')) || (!Vela_SEO_GSC::enabled() && (empty($s['auto_resubmit']) || !Vela_SEO_IndexNow::enabled()))) { Vela_Queue::clear(self::CRON); return; }
        if (!Vela_Queue::next_scheduled(self::CRON)) {
            $tomorrow = current_datetime()->modify('tomorrow')->setTime(3, 0)->getTimestamp();
            Vela_Queue::recurring($tomorrow, DAY_IN_SECONDS, self::CRON);
        }
    }

    public function run_daily() {
        if (class_exists('Vela_Features') && !Vela_Features::on('search_services', true)) return;
        $s = self::settings();
        $this->run(['limit' => max(1, (int) $s['daily_limit'])]);
    }

    private function table() {
        global $wpdb;
        return $wpdb->prefix . 'vela_seo_index';
    }

    /**
     * 取一批待检查的文章（最久未查优先，排除 noindex 与非公开状态）。
     */
    private function candidates($limit) {
        global $wpdb;
        $s = self::settings();
        $types = (array) ($s['post_types'] ?: ['post', 'page']);
        $types_sql = implode(',', array_fill(0, count($types), '%s'));

        $sql = "SELECT p.ID
                FROM {$wpdb->posts} p
                LEFT JOIN {$this->table()} si ON si.post_id = p.ID AND si.engine = 'google'
                WHERE p.post_status = 'publish'
                  AND p.post_password = ''
                  AND p.post_type IN ({$types_sql})
                  AND (SELECT COUNT(*) FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key = '_vela_noindex' AND pm.meta_value = '1') = 0
                ORDER BY si.last_checked IS NULL DESC, si.last_checked ASC, p.post_modified DESC
                LIMIT %d";

        $args = array_merge($types, [$limit]);
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare($sql, $args)));
    }

    private function upsert($post_id, $url, $state, $coverage, $detail) {
        global $wpdb;
        $now = current_time('mysql');
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE url = %s AND engine = 'google'",
            $url
        ));
        if ($existing) {
            $wpdb->update($this->table(), [
                'post_id' => $post_id,
                'state' => $state,
                'coverage' => $coverage,
                'detail' => $detail,
                'last_checked' => $now,
                'updated_at' => $now,
            ], ['id' => $existing->id]);
        } else {
            $wpdb->insert($this->table(), [
                'post_id' => $post_id,
                'url' => $url,
                'engine' => 'google',
                'state' => $state,
                'coverage' => $coverage,
                'detail' => $detail,
                'last_checked' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function mark_submitted(array $urls) {
        global $wpdb;
        if (!$urls) return;
        $now = current_time('mysql');
        foreach ($urls as $url) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table()} SET last_submitted = %s, updated_at = %s WHERE url = %s AND engine = 'google'",
                $now, $now, $url
            ));
        }
    }

    /**
     * 执行一轮检查 + 重提。返回摘要数组。
     */
    public function run($args = []) {
        $s = self::settings();
        $limit = max(1, min(2000, (int) ($args['limit'] ?? $s['daily_limit'])));
        $summary = ['checked' => 0, 'indexed' => 0, 'not_indexed' => 0, 'errors' => 0, 'resubmitted' => 0, 'sitemap' => false, 'messages' => []];
        if (class_exists('Vela_Features') && !Vela_Features::on('search_services', true)) { $summary['messages'][] = '搜索引擎服务总开关已关闭。'; return $summary; }

        if (!Vela_SEO_GSC::enabled()) {
            $summary['messages'][] = 'Google Search Console 未启用，跳过收录检查。';
        } elseif (!get_option('blog_public',true)) {
            $summary['messages'][]='本站禁止搜索引擎索引，跳过收录检查与重提。';
            return $summary;
        } else {
            $ids = $this->candidates($limit);
            foreach ($ids as $post_id) {
                $url = get_permalink($post_id);
                if (!$url) continue;

                $result = Vela_SEO_GSC::inspect($url);
                if (is_wp_error($result)) {
                    $summary['errors']++;
                    $summary['messages'][] = '#' . $post_id . ' ' . $result->get_error_message();
                    // Persist an attempted error so untouched candidates can move ahead on the next run.
                    $error_code=method_exists($result,'get_error_code')?$result->get_error_code():'gsc_error';
                    $this->upsert($post_id,$url,'error',substr($result->get_error_message(),0,255),wp_json_encode(['code'=>$error_code]));
                    if ($error_code==='gsc_quota' || $summary['errors'] >= 5) break;
                    continue;
                }

                $this->upsert($post_id, $url, $result['state'], $result['coverage'], $result['detail']);
                $summary['checked']++;
                if ($result['state'] === 'indexed') $summary['indexed']++;
                elseif ($result['state'] === 'not_indexed') $summary['not_indexed']++;
            }
        }

        if (!empty($s['auto_resubmit'])) {
            $resubmit = $this->resubmit_unindexed(true);
            $summary['resubmitted'] = $resubmit['submitted'];
            $summary['sitemap'] = $resubmit['sitemap'];
            if (!empty($resubmit['messages'])) {
                $summary['messages'] = array_merge($summary['messages'], $resubmit['messages']);
            }
        }

        Vela_Inquiry_Submission::log(0, 'seo', sprintf(
            '收录检查：检查 %d（已收录 %d / 未收录 %d / 错误 %d），重提 %d，站点地图 %s',
            $summary['checked'], $summary['indexed'], $summary['not_indexed'], $summary['errors'],
            $summary['resubmitted'], $summary['sitemap'] ? '已重提' : '未重提'
        ), ['summary' => $summary]);

        return $summary;
    }

    /**
     * 重提所有「未收录且超过冷却期」的 URL。
     */
    public function resubmit_unindexed($respect_cooldown = true) {
        global $wpdb;
        $s = self::settings();
        $out = ['submitted' => 0, 'sitemap' => false, 'messages' => []];
        if (class_exists('Vela_Features') && (!Vela_Features::on('search_services', true) || ($respect_cooldown && empty($s['auto_resubmit'])))) { $out['messages'][] = '搜索引擎服务或自动重提已关闭。'; return $out; }
        if(!get_option('blog_public',true)){$out['messages'][]='本站禁止搜索引擎索引，未提交网址或站点地图。';return $out;}

        $cooldown = max(0, (int) $s['resubmit_cooldown_days']) * DAY_IN_SECONDS;
        $threshold = wp_date('Y-m-d H:i:s', time() - $cooldown);

        $where = "engine = 'google' AND state = 'not_indexed'";
        if ($respect_cooldown) {
            $where .= $wpdb->prepare(' AND (last_submitted IS NULL OR last_submitted < %s)', $threshold);
        }
        $rows = $wpdb->get_results("SELECT url FROM {$this->table()} WHERE {$where} LIMIT 1000", ARRAY_A);
        $urls = Vela_SEO_IndexNow::eligible_urls(array_column((array) $rows, 'url'));

        if ($urls && Vela_SEO_IndexNow::enabled()) {
            $result = Vela_SEO_IndexNow::submit($urls);
            if (is_wp_error($result)) {
                $out['messages'][] = 'IndexNow：' . $result->get_error_message();
            } else {
                $out['submitted'] = (int) $result['submitted'];
                $this->mark_submitted($result['submitted_urls']??[]);
                if (!empty($result['error'])) {
                    $out['messages'][] = 'IndexNow 部分批次：' . $result['error'];
                }
            }
        } elseif ($urls && !Vela_SEO_IndexNow::enabled()) {
            $out['messages'][] = 'IndexNow 未启用，未执行重提。';
        }

        // GSC 站点地图重提（每天最多一次：缓存判断）
        if ($urls && Vela_SEO_GSC::enabled()) {
            $last = get_option('vela_seo_last_sitemap_submit', 0);
            if (time() - (int) $last > DAY_IN_SECONDS) {
                $result = Vela_SEO_GSC::submit_sitemap();
                if (is_wp_error($result)) {
                    $out['messages'][] = 'GSC 站点地图：' . $result->get_error_message();
                } else {
                    $out['sitemap'] = true;
                    update_option('vela_seo_last_sitemap_submit', time());
                }
            }
        }

        Vela_Inquiry_Submission::log(0, 'seo', sprintf('重提未收录 URL：%d 条，站点地图 %s', $out['submitted'], $out['sitemap'] ? '已重提' : '未重提'), ['urls' => array_slice($urls, 0, 50)]);
        return $out;
    }
}
