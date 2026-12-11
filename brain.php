<?php
// AI decisions. Code works out the facts, Claude makes the judgement, the team makes the decision.
// The team's final decisions are saved and fed back into the next run, so the calls get closer to how the team thinks.
// Nothing here ever changes an ad, a budget or a status in Meta.

const BRAIN_MODEL = 'claude-opus-5-5';
const BRAIN_RUNS_PER_DAY = 12;
const BRAIN_GAP_MINUTES = 5;
// A run that has shown no result after this long is treated as dead.
const BRAIN_STALE_SECONDS = 600;
// US dollars per million tokens, used only to show what a run cost.
const BRAIN_PRICE = ['in' => 4.0, 'out' => 20.0];
const PILLARS = ['Ghar', 'Rishte', 'Mann', 'Career', 'Festival and devotional', 'Other'];
const HOOKS = ['Fear', 'Curiosity', 'Worry', 'Timely', 'Other'];
const AD_ACTIONS = ['scale', 'hold', 'cut', 'stop', 'wait'];

class BrainError extends Exception {}

// ---------- Key and team PIN, kept in a private file ----------

function brain_secret_path(): string {
    return getenv('MS_BRAIN') ?: __DIR__ . '/private/brain.php';
}

function brain_secret(): array {
    $f = brain_secret_path();
    $s = is_file($f) ? (require $f) : [];
    return is_array($s) ? $s : [];
}

function brain_secret_save(array $s): bool {
    $ok = @file_put_contents(brain_secret_path(), "<?php\nreturn " . var_export($s, true) . ";\n", LOCK_EX) !== false;
    if ($ok) @chmod(brain_secret_path(), 0600);
    return $ok;
}

// Checks the team PIN. Ten wrong tries in an hour lock it for the rest of that hour.
function pin_ok(string $pin): bool {
    $hash = brain_secret()['pin_hash'] ?? '';
    if ($hash === '') return false;
    $fails = array_values(array_filter((array)kv_get('pin_fails', []), fn($t) => $t > time() - 3600));
    if (count($fails) >= 10) throw new BrainError('Too many wrong PIN tries. Wait an hour.');
    if (password_verify($pin, $hash)) return true;
    $fails[] = time();
    kv_set('pin_fails', $fails);
    return false;
}

// ---------- Playbook: how the team wants calls made, in plain words ----------

function brain_playbook_default(): string {
    return implode("\n", [
        'Goal. Get Instagram followers at the lowest cost inside a fixed budget, and learn which content works so the team can make more of it.',
        'Main number. Cost per follower that Meta credits to the ad, checked against how much the page really grew. Cost per profile visit is a side signal only. Cheap visits with few follows is a bad ad. Costly visits with cheap follows is a good ad.',
        'Scaling. One clearly strong day is enough to raise an ad. Raise by 30 to 50 percent, not double. The cheapest follower source gets money first. The budget sits on the ad set, so a raise goes to every ad in it.',
        'Stopping. Two days of costly followers that are getting worse is enough to stop. Do not wait for a spend minimum. Never stop a good ad on one bad day.',
        'Reference levels, not hard rules. Under about ₹1.20 a follower is good. Above about ₹2.00 is costly.',
        'Budget. The month budget is a target to spend, not a ceiling. Do not leave money unspent while a cheap follower source can take more.',
        'New ads. The team launches about one new ad a day at ₹150 to ₹200. Say which organic post to boost next and why.',
        'Content. Faceless content only. Every ad is also a content test. Say what today\'s numbers suggest about which topics and hooks turn viewers into followers.',
        'Festival ads end on the festival day.',
        'Before launch the only ask is to follow the page. From 1 December the goal changes to app installs.',
    ]);
}

function brain_playbook(): string {
    $p = kv_get('brain_playbook');
    return is_string($p) && trim($p) !== '' ? $p : brain_playbook_default();
}

// ---------- Fact sheet ----------

function r2($v): float { return round((float)$v, 2); }
function per($spend, $n): ?float { return $n > 0 ? round($spend / $n, 2) : null; }

function targeting_summary(?string $json): string {
    $t = $json ? json_decode($json, true) : null;
    if (!is_array($t)) return 'Not read yet';
    $parts = [];
    $geo = $t['geo_locations']['countries'] ?? [];
    if ($geo) $parts[] = 'Countries ' . implode(', ', $geo);
    if (isset($t['age_min']) || isset($t['age_max'])) $parts[] = 'Age ' . ($t['age_min'] ?? '18') . ' to ' . ($t['age_max'] ?? '65+');
    $names = fn($list) => implode(', ', array_slice(array_values(array_filter(array_map(fn($x) => (string)($x['name'] ?? ''), (array)$list))), 0, 6));
    $interests = [];
    foreach (($t['flexible_spec'] ?? []) as $spec) foreach ($spec as $group) if (is_array($group)) foreach ($group as $x) if (!empty($x['name'])) $interests[] = $x['name'];
    if ($interests) $parts[] = 'Interests ' . implode(', ', array_slice(array_unique($interests), 0, 8));
    if (!empty($t['custom_audiences'])) $parts[] = 'Includes ' . $names($t['custom_audiences']);
    if (!empty($t['excluded_custom_audiences'])) $parts[] = 'Excludes ' . $names($t['excluded_custom_audiences']);
    if (!$interests && empty($t['custom_audiences'])) $parts[] = 'Broad';
    $adv = $t['targeting_automation']['advantage_audience'] ?? null;
    if ($adv !== null) $parts[] = 'Advantage+ audience ' . ($adv ? 'on' : 'off');
    return implode('. ', $parts);
}

function shortcode(string $url): string {
    return preg_match('#/(?:p|reel|reels|tv)/([^/?]+)#', $url, $m) ? $m[1] : '';
}

function brain_facts(): array {
    $pdo = db();
    $today = date('Y-m-d');
    $yday = date('Y-m-d', strtotime('-1 day'));
    $d7 = date('Y-m-d', strtotime('-7 days'));
    $d3 = date('Y-m-d', strtotime('-3 days'));
    $from = follows_reported_from(); // first day Meta credited follows to ads

    // Account.
    // This month's plan: target, budget and days left. It rolls over on the 1st of every month.
    $mp = month_plan($today);
    $spent = (float)$mp['spent'];
    $daysLeft = max(1, (int)$mp['days_left']);
    $folNow = (int)($pdo->query('SELECT followers FROM ig_followers ORDER BY day DESC LIMIT 1')->fetchColumn() ?: 0);
    $counts = [];
    foreach ($pdo->query('SELECT day, followers FROM ig_followers') as $r) $counts[$r['day']] = (int)$r['followers'];
    $igNew = [];
    foreach ($pdo->query('SELECT day, new_followers FROM ig_daily') as $r) $igNew[$r['day']] = (int)$r['new_followers'];
    $daily = [];
    $st = $pdo->prepare('SELECT day, SUM(spend) AS spend, SUM(visits) AS visits, SUM(follows) AS follows FROM ad_daily WHERE day >= ? GROUP BY day ORDER BY day');
    $st->execute([$d7]);
    foreach ($st as $r) {
        $prev = date('Y-m-d', strtotime($r['day'] . ' -1 day'));
        $growth = $igNew[$r['day']] ?? ((isset($counts[$r['day']], $counts[$prev])) ? $counts[$r['day']] - $counts[$prev] : null);
        $daily[] = ['date' => $r['day'], 'spend' => r2($r['spend']), 'follows_credited_to_ads' => (int)$r['follows'], 'page_growth_all_sources' => $growth, 'is_today_so_far' => $r['day'] === $today];
    }
    $goal = $mp['target'];
    $toGo = $goal !== null ? max(0, $goal - $folNow) : null;
    // A month with no budget decided yet has no "left". The engine is told so, and must not judge spend against a plan.
    $left = $mp['budget'] !== null ? max(0, $mp['budget'] - $spent) : null;

    // Ad sets, with budget changes read from the budget saved at every pull.
    $changes = [];
    $st = $pdo->prepare("SELECT entity_id, pulled_at, daily_budget FROM snapshots WHERE kind='adset' AND pulled_at >= ? ORDER BY entity_id, pulled_at");
    $st->execute([date('Y-m-d 00:00:00', strtotime('-10 days'))]);
    $lastB = [];
    foreach ($st as $r) {
        $id = (string)$r['entity_id'];
        $b = (float)$r['daily_budget'];
        if (isset($lastB[$id]) && abs($lastB[$id] - $b) > 0.5) $changes[$id][] = ['date' => substr($r['pulled_at'], 0, 10), 'from' => (int)$lastB[$id], 'to' => (int)$b];
        $lastB[$id] = $b;
    }
    $sets = [];
    foreach ($pdo->query('SELECT * FROM adsets') as $r) $sets[(string)$r['adset_id']] = $r;

    // Posts, to link an ad to the post it boosts.
    // Most ads here are made as new ads, not boosts of the post, so Meta gives no id that ties them together. The caption is the fallback link.
    $capKey = function (string $t): string {
        $t = function_exists('mb_strtolower') ? mb_strtolower($t) : strtolower($t);
        $t = trim(preg_replace('/\s+/u', ' ', $t));
        return function_exists('mb_substr') ? mb_substr($t, 0, 45) : substr($t, 0, 45);
    };
    $media = [];
    $byCode = [];
    $byCap = [];
    foreach ($pdo->query('SELECT * FROM ig_media ORDER BY posted_at DESC') as $m) {
        $media[(string)$m['media_id']] = $m;
        $c = shortcode((string)$m['permalink']);
        if ($c !== '') $byCode[$c] = (string)$m['media_id'];
        $k = $capKey((string)$m['caption']);
        if (strlen($k) >= 25 && !isset($byCap[$k])) $byCap[$k] = (string)$m['media_id'];
    }
    $tags = [];
    foreach ($pdo->query('SELECT * FROM content_tags') as $t) $tags[$t['item_kind'] . ':' . $t['item_id']] = ['pillar' => $t['pillar'], 'hook' => $t['hook'], 'topic' => $t['topic']];
    $week = [];
    foreach ((array)kv_get('ads_week', []) as $w) $week[(string)$w['id']] = $w;

    // Ads. Live ones in full. Ads that stopped in the last 7 days in short.
    $rows = [];
    $st = $pdo->prepare('SELECT * FROM ad_daily WHERE day >= ? ORDER BY day');
    $st->execute([date('Y-m-d', strtotime('-8 days'))]);
    foreach ($st as $r) $rows[(string)$r['ad_id']][] = $r;
    $life = [];
    if ($from) {
        $st = $pdo->prepare('SELECT ad_id, SUM(spend) AS spend, SUM(visits) AS visits, SUM(follows) AS follows, COUNT(*) AS days FROM ad_daily WHERE day >= ? AND day < ? AND spend > 0 GROUP BY ad_id');
        $st->execute([$from, $today]);
        foreach ($st as $r) $life[(string)$r['ad_id']] = $r;
    }
    $first = [];
    foreach ($pdo->query('SELECT ad_id, MIN(day) AS d, COUNT(*) AS n FROM ad_daily WHERE spend > 0 GROUP BY ad_id') as $r) $first[(string)$r['ad_id']] = $r;
    $sum = function (array $list, string $a, string $b) {
        $o = ['spend' => 0.0, 'visits' => 0, 'follows' => 0, 'days' => 0];
        foreach ($list as $r) if ($r['day'] >= $a && $r['day'] <= $b) { $o['spend'] += (float)$r['spend']; $o['visits'] += (int)$r['visits']; $o['follows'] += (int)$r['follows']; $o['days']++; }
        return ['days' => $o['days'], 'spend' => r2($o['spend']), 'follows' => $o['follows'], 'visits' => $o['visits'], 'cost_per_follower' => per($o['spend'], $o['follows']), 'cost_per_visit' => per($o['spend'], $o['visits'])];
    };
    $live = [];
    $stopped = [];
    $boosted = [];
    foreach ($pdo->query('SELECT * FROM ads') as $a) {
        $id = (string)$a['ad_id'];
        $list = $rows[$id] ?? [];
        $set = $sets[(string)$a['adset_id']] ?? null;
        $isLive = $a['status'] === 'ACTIVE' && $set && $set['status'] === 'ACTIVE';
        if (!$isLive && !$list) continue;
        $cr = !empty($a['creative_json']) ? json_decode($a['creative_json'], true) : [];
        $mid = (string)($cr['source_instagram_media_id'] ?? '');
        if (!isset($media[$mid])) $mid = $byCode[shortcode((string)($cr['instagram_permalink_url'] ?? ''))] ?? '';
        $adText = trim(preg_replace('/\s+/u', ' ', (string)($cr['body'] ?? '')));
        if ($mid === '' && $adText !== '') $mid = $byCap[$capKey($adText)] ?? '';
        $post = $media[$mid] ?? null;
        if ($post && $isLive) $boosted[$mid] = true;
        $lf = $life[$id] ?? null;
        $base = [
            'ad_id' => $id, 'name' => short_ad_name($id, (string)$a['name']), 'name_in_ads_manager' => (string)$a['name'],
            'adset_id' => (string)$a['adset_id'], 'adset_name' => $set['name'] ?? '',
            'first_day_with_spend' => $first[$id]['d'] ?? null, 'days_with_spend' => (int)($first[$id]['n'] ?? 0),
            'post' => $post ? ['media_id' => $mid, 'caption' => $post['caption'], 'type' => $post['product_type'] === 'REELS' ? 'Reel' : 'Post', 'posted' => substr((string)$post['posted_at'], 0, 10)] : null,
            'ad_text' => $adText !== '' ? (function_exists('mb_substr') ? mb_substr($adText, 0, 160) : substr($adText, 0, 160)) : null,
            'known_tags' => $tags['ad:' . $id] ?? null,
            'since_meta_reported_follows' => $lf ? ['days' => (int)$lf['days'], 'spend' => r2($lf['spend']), 'follows' => (int)$lf['follows'], 'visits' => (int)$lf['visits'], 'cost_per_follower' => per($lf['spend'], $lf['follows']), 'cost_per_visit' => per($lf['spend'], $lf['visits'])] : null,
        ];
        if ($isLive) {
            $days = [];
            foreach ($list as $r) if ($r['day'] >= $d7) {
                $days[] = ['date' => $r['day'], 'spend' => r2($r['spend']), 'follows' => (int)$r['follows'], 'visits' => (int)$r['visits'], 'cost_per_follower' => per($r['spend'], $r['follows']), 'cost_per_visit' => per($r['spend'], $r['visits']), 'is_today_so_far' => $r['day'] === $today];
            }
            $live[] = $base + [
                'daily' => $days,
                'last_3_finished_days' => $sum($list, $d3, $yday),
                'yesterday' => $sum($list, $yday, $yday),
                'today_so_far' => $sum($list, $today, $today),
                'times_seen_per_person_7_days' => isset($week[$id]) ? round((float)$week[$id]['frequency'], 2) : null,
            ];
        } elseif ($list && end($list)['day'] >= $d7) {
            $stopped[] = ['ad_id' => $id, 'name' => $base['name'], 'adset_name' => $base['adset_name'], 'last_day_with_spend' => end($list)['day'], 'known_tags' => $base['known_tags'], 'post' => $base['post'], 'since_meta_reported_follows' => $base['since_meta_reported_follows']];
        }
    }
    $setFacts = [];
    $liveBudget = 0;
    foreach ($sets as $id => $s) {
        $id = (string)$id; // PHP turns numeric array keys into integers
        $mine = array_values(array_filter($live, fn($a) => $a['adset_id'] === $id));
        if ($s['status'] !== 'ACTIVE' || !$mine) continue;
        $liveBudget += (float)$s['daily_budget'];
        $setFacts[] = ['adset_id' => $id, 'name' => $s['name'], 'daily_budget' => (int)$s['daily_budget'], 'budget_changes_last_10_days' => $changes[$id] ?? [],
            'audience' => targeting_summary($s['targeting_json'] ?? null), 'live_ads' => array_map(fn($a) => $a['name'], $mine)];
    }

    // Organic posts from the last 21 days.
    $prevSnap = [];
    $st = $pdo->prepare('SELECT media_id, views FROM ig_media_daily WHERE day = ?');
    $st->execute([$yday]);
    foreach ($st as $r) $prevSnap[(string)$r['media_id']] = $r['views'];
    $posts = [];
    foreach ($media as $mid => $m) {
        $mid = (string)$mid;
        if ($m['posted_at'] < date('Y-m-d', strtotime('-21 days'))) continue;
        $reach = (int)($m['reach'] ?? 0);
        $posts[] = ['media_id' => $mid, 'caption' => $m['caption'], 'type' => $m['product_type'] === 'REELS' ? 'Reel' : 'Post', 'posted' => substr((string)$m['posted_at'], 0, 10),
            'views' => $m['views'] === null ? null : (int)$m['views'], 'reach' => $m['reach'] === null ? null : $reach, 'likes' => (int)$m['likes'], 'comments' => (int)$m['comments'],
            'shares' => $m['shares'] === null ? null : (int)$m['shares'], 'saves' => $m['saved'] === null ? null : (int)$m['saved'], 'reposts' => ($m['reposts'] ?? null) === null ? null : (int)$m['reposts'],
            'avg_watch_seconds' => $m['avg_watch_ms'] ? round($m['avg_watch_ms'] / 1000, 1) : null,
            'shares_per_1000_reached' => $reach > 0 && $m['shares'] !== null ? round(1000 * $m['shares'] / $reach, 1) : null,
            'views_gained_today' => isset($prevSnap[$mid]) && $m['views'] !== null && $prevSnap[$mid] !== null ? (int)$m['views'] - (int)$prevSnap[$mid] : null,
            'being_boosted_now' => isset($boosted[$mid]), 'known_tags' => $tags['media:' . $mid] ?? null];
        if (count($posts) >= 25) break;
    }

    // What the team decided before, and how it turned out.
    $log = [];
    foreach ($pdo->query('SELECT * FROM brain_decisions ORDER BY decided_at DESC LIMIT 30') as $d) {
        $log[] = ['date' => $d['day'], 'kind' => $d['kind'], 'item' => $d['item_name'], 'ai_said' => trim($d['ai_action'] . ($d['ai_budget'] ? ' to ₹' . $d['ai_budget'] : '')),
            'team_did' => trim($d['final_action'] . ($d['final_budget'] ? ' to ₹' . $d['final_budget'] : '')), 'agreed' => (bool)$d['agreed'], 'team_reason' => (string)$d['reason'],
            'result' => $d['outcome_json'] ? (json_decode($d['outcome_json'], true)['note'] ?? null) : null];
    }

    return [
        'now' => date('Y-m-d H:i') . ' IST', 'today' => $today,
        'account' => [
            'month' => $mp['label'] . ' ' . substr($mp['month'], 0, 4), 'month_budget' => $mp['budget'], 'month_budget_is_set' => $mp['budget'] !== null,
            'spent_this_month' => r2($spent), 'budget_left' => $left === null ? null : r2($left), 'days_left_including_today' => $daysLeft,
            'budget_per_day_to_spend_it_all' => $left === null ? null : (int)round($left / $daysLeft), 'live_daily_budgets_total' => (int)$liveBudget,
            'followers_now' => $folNow, 'followers_at_start_of_month' => $mp['opening'], 'follower_goal' => $goal, 'follower_goal_by' => $mp['end'], 'followers_to_go' => $toGo,
            'followers_needed_per_day' => $toGo === null ? null : (int)ceil($toGo / $daysLeft),
            'cost_per_follower_if_ads_did_it_all' => ($left !== null && $toGo > 0) ? round($left / $toGo, 2) : null,
            'meta_started_crediting_follows_on' => $from, 'last_days' => $daily,
        ],
        'ad_sets' => $setFacts, 'live_ads' => $live, 'ads_stopped_in_last_7_days' => $stopped, 'organic_posts' => $posts, 'team_decision_log' => $log,
    ];
}

// ---------- The call to Claude ----------

function brain_schema(): array {
    $str = ['type' => 'string'];
    $list = fn($items) => ['type' => 'array', 'items' => $items];
    $obj = fn($props) => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
    $tag = ['pillar' => ['type' => 'string', 'enum' => PILLARS], 'hook' => ['type' => 'string', 'enum' => HOOKS], 'topic' => $str];
    return $obj([
        'headline' => $str,
        'summary' => $str,
        'warnings' => $list($str),
        'ads' => $list($obj([
            'ad_id' => $str,
            'action' => ['type' => 'string', 'enum' => AD_ACTIONS],
            'adset_daily_budget_after' => ['type' => 'integer'],
            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
            'reasons' => $list($str),
            'what_would_change_this' => $str,
        ] + $tag)),
        'boost_next' => $list($obj(['media_id' => $str, 'why' => $str, 'daily_budget' => ['type' => 'integer'], 'audience' => $str])),
        'audience_changes' => $list($obj(['adset_id' => $str, 'change' => $str, 'why' => $str])),
        'content_learnings' => $list($str),
        'post_tags' => $list($obj(['media_id' => $str] + $tag)),
        'stopped_ad_tags' => $list($obj(['ad_id' => $str] + $tag)),
    ]);
}

function brain_system(): string {
    return implode("\n", [
        'You are the ad decision analyst for MySootra, an astrology and devotional app in India that is growing its Instagram page before launch.',
        'Each day you get a fact sheet as JSON. Decide what the team should do with each live ad, which post to boost next, which audience changes to make, and what the numbers say about content.',
        '',
        'How the team wants calls made:',
        brain_playbook(),
        '',
        'Rules for your answer:',
        '- Use only numbers that appear in the fact sheet. Do not work out new numbers other than a proposed budget. Quote rupee amounts exactly as given.',
        '- Give exactly one entry in "ads" for every ad in live_ads, using its ad_id.',
        '- action is one of scale, hold, cut, stop, wait. Use wait only when there is too little data to judge, and say what you are waiting for.',
        '- adset_daily_budget_after is the daily budget you propose for that ad\'s ad set, in whole rupees. Use 0 when you propose no budget change or the action is stop. Ads in the same ad set must carry the same number.',
        '- Keep the plan inside the money. Compare the total of live daily budgets after your changes with budget_per_day_to_spend_it_all and say in summary if it is over or under.',
        '- If month_budget_is_set is false, no budget has been decided for this month. Say that in the summary in one short sentence, and do not call the plan over or under.',
        '- follower_goal is the follower count to reach by follower_goal_by. It is a new target every month. followers_needed_per_day is what that takes from today.',
        '- reasons are 2 to 4 short plain sentences. Lead with cost per follower. Mention the trend across days.',
        '- today_so_far is a part day. Do not judge an ad on it alone.',
        '- Meta\'s follower credit can run higher than real page growth. Compare follows_credited_to_ads with page_growth_all_sources and add a warning when the gap is large or when one ad\'s numbers look unusual.',
        '- boost_next has up to 3 organic posts that are not being boosted now, by media_id. Prefer posts whose topic matches what is winning in ads and that show strong shares, saves or views for their age. Give a daily budget and an audience.',
        '- audience_changes has up to 3 entries. Use an existing adset_id, or "new" for a new ad set. Only suggest a change the numbers support.',
        '- content_learnings has 2 to 4 sentences on which topics and hooks turn viewers into followers. Say when the data is thin.',
        '- Tag every live ad, every organic post in post_tags, and every ad in ads_stopped_in_last_7_days in stopped_ad_tags, with pillar, hook and a topic of 2 to 4 words. Keep known_tags as they are unless clearly wrong.',
        '- Read team_decision_log. Where the team overrode an earlier call, learn from their reason and from the result. Do not repeat a call the team has already rejected unless the numbers have changed, and say what changed.',
        '- Write for a busy team. Short sentences, everyday words, no jargon, no em dashes.',
    ]);
}

// Sends one request to Claude and reads the answer as a stream. Streaming keeps bytes flowing, so a long answer is not dropped
// by a timeout on the way, and $onProgress can report how far the answer has got.
function claude_post(array $body, string $key, ?callable $onProgress = null, int $timeout = 240): array {
    $mock = getenv('MS_CLAUDE_MOCK');
    if ($mock) {
        $fn = require $mock;
        $j = $fn($body);
        if (isset($j['error'])) throw new BrainError('Claude error. ' . ($j['error']['message'] ?? 'Unknown error'));
        return $j;
    }
    $body['stream'] = true;
    $buf = '';
    $raw = '';
    $text = '';
    $notes = 0; // characters of thinking that have arrived
    $out = ['model' => (string)$body['model'], 'stop_reason' => null, 'usage' => ['input_tokens' => 0, 'output_tokens' => 0]];
    $err = null;
    $last = 0;
    $ch = curl_init(getenv('MS_CLAUDE_URL') ?: 'https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_NOSIGNAL => true,
        CURLOPT_HTTPHEADER => ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01', 'content-type: application/json', 'accept: text/event-stream'],
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, &$raw, &$text, &$notes, &$out, &$err, &$last, $onProgress) {
            if (strlen($raw) < 4000) $raw .= $chunk;
            $buf .= $chunk;
            while (($pos = strpos($buf, "\n")) !== false) {
                $line = rtrim(substr($buf, 0, $pos), "\r");
                $buf = substr($buf, $pos + 1);
                if (strncmp($line, 'data:', 5) !== 0) continue;
                $e = json_decode(trim(substr($line, 5)), true);
                if (!is_array($e)) continue;
                $type = $e['type'] ?? '';
                if ($type === 'message_start') {
                    $out['model'] = (string)($e['message']['model'] ?? $out['model']);
                    $out['usage']['input_tokens'] = (int)($e['message']['usage']['input_tokens'] ?? 0);
                } elseif ($type === 'content_block_delta' && ($e['delta']['type'] ?? '') === 'text_delta') {
                    $text .= $e['delta']['text'];
                } elseif ($type === 'content_block_delta') {
                    $notes += strlen((string)($e['delta']['thinking'] ?? ''));
                } elseif ($type === 'message_delta') {
                    if (isset($e['delta']['stop_reason'])) $out['stop_reason'] = $e['delta']['stop_reason'];
                    if (isset($e['usage']['output_tokens'])) $out['usage']['output_tokens'] = (int)$e['usage']['output_tokens'];
                } elseif ($type === 'error') {
                    $err = (string)($e['error']['message'] ?? 'Unknown error');
                }
            }
            if ($onProgress && time() - $last >= 3) { $last = time(); $onProgress(strlen($text), $notes); }
            return strlen($chunk);
        }]);
    $ok = curl_exec($ch);
    $curlErr = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err !== null) throw new BrainError('Claude error. ' . $err);
    if ($status !== 200) {
        $j = json_decode($raw, true); // a refused request comes back as plain JSON, not as a stream
        if (isset($j['error']['message'])) throw new BrainError('Claude error ' . $status . '. ' . $j['error']['message']);
        throw new BrainError($ok === false ? 'Could not reach Claude. ' . $curlErr : 'Claude answered with status ' . $status . '.');
    }
    if ($ok === false) throw new BrainError('The connection to Claude dropped part way. ' . $curlErr . ' ' . strlen($text) . ' characters had arrived.');
    $out['content'] = [['type' => 'text', 'text' => $text]];
    return $out;
}

// A tiny request to confirm the key, the model name and the connection. Run from the page by someone with the team PIN.
function brain_test(): array {
    $res = ['at' => date('Y-m-d H:i:s'), 'model' => cfg()['brain_model'] ?? BRAIN_MODEL, 'steps' => []];
    $key = (string)(brain_secret()['key'] ?? '');
    $tests = [
        'Plain reply' => [],
        'Reply in a fixed shape' => ['output_config' => ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object', 'properties' => ['word' => ['type' => 'string']], 'required' => ['word'], 'additionalProperties' => false]]]],
        'Engine answer shape' => ['output_config' => ['format' => ['type' => 'json_schema', 'schema' => brain_schema()]], 'max_tokens' => 300, 'messages' => [['role' => 'user', 'content' => 'There are no ads today. Return the shape with empty lists and one short sentence in headline and summary.']]],
    ];
    foreach ($tests as $name => $extra) {
        $t0 = microtime(true);
        $row = ['test' => $name];
        try {
            $r = claude_post($extra + ['model' => $res['model'], 'max_tokens' => 40, 'messages' => [['role' => 'user', 'content' => 'Reply with the single word ok.']]], $key, null, 150);
            $row += ['ok' => true, 'model' => $r['model'], 'stop_reason' => $r['stop_reason'], 'tokens_in' => $r['usage']['input_tokens'], 'tokens_out' => $r['usage']['output_tokens'], 'reply' => substr($r['content'][0]['text'], 0, 120)];
        } catch (Throwable $e) {
            $row += ['ok' => false, 'error' => $e->getMessage()];
        }
        $row['seconds'] = round(microtime(true) - $t0, 1);
        $res['steps'][] = $row;
        kv_set('brain_test', $res);
        if (!$row['ok']) break;
    }
    return $res;
}

// Asks Claude one question and gets JSON back in a fixed shape.
function claude_json(string $system, string $user, array $schema, ?callable $onProgress = null): array {
    $key = brain_secret()['key'] ?? '';
    if ($key === '' && !getenv('MS_CLAUDE_MOCK')) throw new BrainError('The Claude API key is not saved yet.');
    $model = cfg()['brain_model'] ?? BRAIN_MODEL;
    // Thinking counts toward max_tokens, so leave room for it on top of the answer.
    $body = ['model' => $model, 'max_tokens' => 16000, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $user]],
        'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]];
    $resp = claude_post($body, $key, $onProgress, 420);
    if (($resp['stop_reason'] ?? '') === 'max_tokens') throw new BrainError('The answer was cut off before it finished. Try again.');
    if (($resp['stop_reason'] ?? '') === 'refusal') throw new BrainError('Claude declined to answer this run.');
    $text = '';
    foreach (($resp['content'] ?? []) as $block) if (($block['type'] ?? '') === 'text') $text .= $block['text'];
    $out = json_decode($text, true);
    if (!is_array($out)) throw new BrainError('The answer was not in the expected shape.');
    $in = (int)($resp['usage']['input_tokens'] ?? 0);
    $o = (int)($resp['usage']['output_tokens'] ?? 0);
    return ['output' => $out, 'model' => (string)($resp['model'] ?? $model), 'tokens_in' => $in, 'tokens_out' => $o, 'cost_usd' => round($in * BRAIN_PRICE['in'] / 1e6 + $o * BRAIN_PRICE['out'] / 1e6, 4)];
}

function brain_call(array $facts, ?callable $onProgress = null): array {
    return claude_json(brain_system(), "Fact sheet for today:\n" . json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), brain_schema(), $onProgress);
}

// ---------- Guardrails: nothing reaches the screen unchecked ----------

function fact_numbers($v, array &$bag): void {
    if (is_array($v)) { foreach ($v as $x) fact_numbers($x, $bag); return; }
    if (is_int($v) || is_float($v)) $bag[] = (float)$v;
}

function brain_guard(array $out, array $facts): array {
    $liveById = [];
    foreach ($facts['live_ads'] as $a) $liveById[$a['ad_id']] = $a;
    $setById = [];
    foreach ($facts['ad_sets'] as $s) $setById[$s['adset_id']] = $s;
    $pick = function ($v, array $allowed, string $default) {
        foreach ($allowed as $x) if (strcasecmp((string)$v, $x) === 0) return $x;
        return $default;
    };
    // Any number in the fact sheet may be quoted, since a reason often compares one ad with another.
    $accountNums = [];
    fact_numbers($facts, $accountNums);
    // Levels written in the playbook may be quoted too.
    if (preg_match_all('/₹\s?([\d,]+(?:\.\d+)?)/u', brain_playbook(), $pm)) foreach ($pm[1] as $n) $accountNums[] = (float)str_replace(',', '', $n);

    $ads = [];
    foreach ((array)($out['ads'] ?? []) as $c) {
        $id = (string)($c['ad_id'] ?? '');
        if (!isset($liveById[$id]) || isset($ads[$id])) continue; // not a live ad, or said twice
        $a = $liveById[$id];
        $set = $setById[$a['adset_id']] ?? null;
        $now = (int)($set['daily_budget'] ?? 0);
        $flags = [];
        $action = $pick($c['action'] ?? '', AD_ACTIONS, 'hold');
        $after = (int)($c['adset_daily_budget_after'] ?? 0);
        if ($action === 'stop' || $action === 'hold' || $action === 'wait') $after = 0;
        if ($action === 'scale') {
            if ($after <= $now) { $flags[] = 'It said scale but gave no higher budget.'; $after = 0; }
            elseif ($now > 0 && $after > 2 * $now) { $flags[] = 'The raise was more than double, so it is capped at double.'; $after = 2 * $now; }
        }
        if ($action === 'cut' && ($after <= 0 || $after >= $now)) { $flags[] = 'It said cut but gave no lower budget.'; $after = 0; }
        if ($after > 0 && $after < 100) { $flags[] = 'The budget was under ₹100, so it is set to ₹100.'; $after = 100; }
        // Every rupee amount in the reasons must be a number from the fact sheet.
        $nums = $accountNums;
        if ($after) { $nums[] = (float)$after; $nums[] = (float)abs($after - $now); }
        $reasons = array_values(array_filter(array_map('strval', (array)($c['reasons'] ?? []))));
        if (preg_match_all('/₹\s?([\d,]+(?:\.\d+)?)/u', implode(' ', $reasons) . ' ' . ($c['what_would_change_this'] ?? ''), $m)) {
            foreach (array_unique($m[1]) as $n) {
                $x = (float)str_replace(',', '', $n);
                $found = false;
                foreach ($nums as $f) if (abs($f - $x) <= max(0.011, abs($f) * 0.005)) { $found = true; break; }
                if (!$found) $flags[] = '₹' . $n . ' is not a number from the data. Check it before acting.';
            }
        }
        $ads[$id] = ['ad_id' => $id, 'name' => $a['name'], 'adset_id' => $a['adset_id'], 'adset_name' => $a['adset_name'], 'action' => $action,
            'budget_now' => $now, 'budget_after' => $after, 'confidence' => $pick($c['confidence'] ?? '', ['high', 'medium', 'low'], 'low'),
            'reasons' => $reasons, 'watch' => (string)($c['what_would_change_this'] ?? ''), 'flags' => $flags,
            'pillar' => $pick($c['pillar'] ?? '', PILLARS, 'Other'), 'hook' => $pick($c['hook'] ?? '', HOOKS, 'Other'), 'topic' => substr(trim((string)($c['topic'] ?? '')), 0, 80),
            'numbers' => ['last_3_days' => $a['last_3_finished_days'], 'yesterday' => $a['yesterday'], 'today' => $a['today_so_far'], 'days_with_spend' => $a['days_with_spend']]];
    }
    foreach ($liveById as $id => $a) {
        $id = (string)$id;
        if (isset($ads[$id])) continue;
        $ads[$id] = ['ad_id' => $id, 'name' => $a['name'], 'adset_id' => $a['adset_id'], 'adset_name' => $a['adset_name'], 'action' => 'wait', 'budget_now' => (int)($setById[$a['adset_id']]['daily_budget'] ?? 0), 'budget_after' => 0,
            'confidence' => 'low', 'reasons' => [], 'watch' => '', 'flags' => ['The AI gave no call for this ad. Run it again.'], 'pillar' => 'Other', 'hook' => 'Other', 'topic' => '',
            'numbers' => ['last_3_days' => $a['last_3_finished_days'], 'yesterday' => $a['yesterday'], 'today' => $a['today_so_far'], 'days_with_spend' => $a['days_with_spend']]];
    }
    // One budget per ad set. If two ads in a set disagree, take the lower and say so.
    $perSet = [];
    foreach ($ads as $c) if ($c['budget_after'] > 0) $perSet[$c['adset_id']][] = $c['budget_after'];
    foreach ($ads as &$c) {
        $vals = array_unique($perSet[$c['adset_id']] ?? []);
        if (count($vals) > 1 && $c['budget_after'] > 0) { $c['flags'][] = 'Ads in this ad set were given different budgets. The lower one is used.'; $c['budget_after'] = min($vals); }
    }
    unset($c);
    // Work out the money in code, not from the answer.
    $after = 0;
    foreach ($setById as $sid => $s) {
        $sid = (string)$sid;
        $mine = array_filter($ads, fn($c) => $c['adset_id'] === $sid);
        if ($mine && !array_filter($mine, fn($c) => $c['action'] !== 'stop')) continue; // every ad in it is stopped
        $prop = array_values(array_filter(array_map(fn($c) => $c['budget_after'], $mine)));
        $after += $prop ? min($prop) : $s['daily_budget'];
    }
    $postsById = [];
    foreach ($facts['organic_posts'] as $p) $postsById[$p['media_id']] = $p;
    $boost = [];
    foreach ((array)($out['boost_next'] ?? []) as $b) {
        $mid = (string)($b['media_id'] ?? '');
        if (!isset($postsById[$mid]) || $postsById[$mid]['being_boosted_now'] || isset($boost[$mid]) || count($boost) >= 3) continue;
        $p = $postsById[$mid];
        $budget = max(100, min(500, (int)($b['daily_budget'] ?? 150)));
        $boost[$mid] = ['media_id' => $mid, 'name' => short_post_name(['media_id' => $mid, 'caption' => $p['caption'], 'product_type' => $p['type'] === 'Reel' ? 'REELS' : 'FEED', 'media_type' => '', 'posted_at' => $p['posted']]),
            'posted' => $p['posted'], 'views' => $p['views'], 'shares' => $p['shares'], 'saves' => $p['saves'], 'why' => (string)($b['why'] ?? ''), 'daily_budget' => $budget, 'audience' => (string)($b['audience'] ?? '')];
        $after += $budget;
    }
    $aud = [];
    foreach ((array)($out['audience_changes'] ?? []) as $i => $x) {
        $sid = (string)($x['adset_id'] ?? '');
        if ($sid !== 'new' && !isset($setById[$sid])) continue;
        if (count($aud) >= 3) break;
        $aud[] = ['key' => $sid . '-' . ($i + 1), 'adset_id' => $sid, 'adset_name' => $sid === 'new' ? 'New ad set' : $setById[$sid]['name'], 'change' => (string)($x['change'] ?? ''), 'why' => (string)($x['why'] ?? '')];
    }
    $tags = [];
    foreach ((array)($out['post_tags'] ?? []) as $t) {
        $mid = (string)($t['media_id'] ?? '');
        if (isset($postsById[$mid])) $tags[$mid] = ['pillar' => $pick($t['pillar'] ?? '', PILLARS, 'Other'), 'hook' => $pick($t['hook'] ?? '', HOOKS, 'Other'), 'topic' => substr(trim((string)($t['topic'] ?? '')), 0, 80)];
    }
    $stoppedIds = array_column($facts['ads_stopped_in_last_7_days'], 'ad_id');
    $adTags = [];
    foreach ((array)($out['stopped_ad_tags'] ?? []) as $t) {
        $id = (string)($t['ad_id'] ?? '');
        if (in_array($id, $stoppedIds, true)) $adTags[$id] = ['pillar' => $pick($t['pillar'] ?? '', PILLARS, 'Other'), 'hook' => $pick($t['hook'] ?? '', HOOKS, 'Other'), 'topic' => substr(trim((string)($t['topic'] ?? '')), 0, 80)];
    }
    $acc = $facts['account'];
    return [
        'headline' => (string)($out['headline'] ?? ''), 'summary' => (string)($out['summary'] ?? ''),
        'warnings' => array_values(array_filter(array_map('strval', (array)($out['warnings'] ?? [])))),
        'ads' => array_values($ads), 'boost_next' => array_values($boost), 'audience_changes' => $aud,
        'content_learnings' => array_values(array_filter(array_map('strval', (array)($out['content_learnings'] ?? [])))),
        'post_tags' => $tags, 'stopped_ad_tags' => $adTags,
        'money' => ['budget_now' => $acc['live_daily_budgets_total'], 'budget_after' => (int)$after, 'per_day_to_spend_it_all' => $acc['budget_per_day_to_spend_it_all'],
            'budget_left' => $acc['budget_left'], 'days_left' => $acc['days_left_including_today'], 'followers_now' => $acc['followers_now'], 'followers_to_go' => $acc['followers_to_go'],
            'month' => $acc['month'] ?? null, 'budget_is_set' => $acc['month_budget_is_set'] ?? true, 'follower_goal' => $acc['follower_goal'] ?? null, 'follower_goal_by' => $acc['follower_goal_by'] ?? null, 'needed_per_day' => $acc['followers_needed_per_day'] ?? null],
    ];
}

// ---------- Run, save, read ----------

// A run has two halves. brain_start does the quick checks and queues a row. brain_finish does the slow part: fresh numbers, the call to Claude, the checks on the answer.
// The web page only does the first half. This server stops any web request after 2 minutes, and Claude can take longer,
// so the second half is done by private/brain_worker.php, which a cron job runs every minute.
function brain_start(string $source = 'button'): int {
    migrate();
    $pdo = db();
    $today = date('Y-m-d');
    $st = $pdo->prepare('SELECT COUNT(*) FROM brain_runs WHERE day = ?');
    $st->execute([$today]);
    if ((int)$st->fetchColumn() >= BRAIN_RUNS_PER_DAY) throw new BrainError('The AI has already run ' . BRAIN_RUNS_PER_DAY . ' times today. That is the daily limit.');
    $last = $pdo->query('SELECT run_at, ok, message FROM brain_runs ORDER BY id DESC LIMIT 1')->fetch();
    if ($last && $last['message'] === 'Running' && strtotime($last['run_at']) > time() - BRAIN_STALE_SECONDS) throw new BrainError('A run is already in progress.');
    if ($source !== 'cron' && $last && (int)$last['ok'] === 1 && strtotime($last['run_at']) > time() - BRAIN_GAP_MINUTES * 60) throw new BrainError('The AI ran a few minutes ago. Wait ' . BRAIN_GAP_MINUTES . ' minutes between runs.');
    if (empty(brain_secret()['key']) && !getenv('MS_CLAUDE_MOCK')) throw new BrainError('The Claude API key is not saved yet.');
    $pdo->prepare("INSERT INTO brain_runs (run_at, day, source, model, ok, message) VALUES (?, ?, ?, '', 0, 'Running')")->execute([date('Y-m-d H:i:s'), $today, $source]);
    $id = (int)$pdo->lastInsertId();
    kv_set('brain_progress', ['run' => $id, 'step' => 'Queued. The server picks it up within a minute', 'seconds' => 0, 'at' => date('Y-m-d H:i:s')]);
    return $id;
}

// Takes the oldest queued run, if there is one. Only one worker can take a given run.
function brain_claim(): ?int {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM brain_runs WHERE message = 'Running' AND model = '' AND run_at > ? ORDER BY id LIMIT 1");
    $st->execute([date('Y-m-d H:i:s', time() - BRAIN_STALE_SECONDS)]);
    $id = $st->fetchColumn();
    if (!$id) return null;
    $up = $pdo->prepare("UPDATE brain_runs SET model = 'starting' WHERE id = ? AND model = ''");
    $up->execute([$id]);
    return $up->rowCount() === 1 ? (int)$id : null;
}

function brain_finish(int $runId): void {
    @set_time_limit(PHP_SAPI === 'cli' ? 0 : 340);
    @ignore_user_abort(true);
    // Every write here opens a new database connection if the old one has gone. The wait for Claude can outlast it.
    $save = function (array $f) use ($runId) {
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
        $args = array_merge(array_values($f), [$runId]);
        try { db()->prepare("UPDATE brain_runs SET $set WHERE id = ?")->execute($args); }
        catch (PDOException $e) { db(true)->prepare("UPDATE brain_runs SET $set WHERE id = ?")->execute($args); }
    };
    // If PHP itself dies, say why instead of leaving the row on Running.
    $done = false;
    register_shutdown_function(function () use (&$done, $save) {
        if ($done) return;
        $e = error_get_last();
        try { $save(['message' => 'The server stopped the run. ' . ($e ? $e['message'] : 'No reason was given.')]); } catch (Throwable $x) { /* nothing more can be done */ }
    });
    $t0 = microtime(true);
    $step = function (string $what) use ($runId, $t0) {
        $note = ['run' => $runId, 'step' => $what, 'seconds' => (int)round(microtime(true) - $t0), 'at' => date('Y-m-d H:i:s')];
        try { kv_set('brain_progress', $note); }
        catch (Throwable $e) { try { db(true); kv_set('brain_progress', $note); } catch (Throwable $x) { /* a progress note must never stop a run */ } }
    };
    try {
        $step('Checking for fresh numbers');
        // Fresh numbers first.
        $pull = last_pull(true);
        if (token() && (!$pull || strtotime($pull['finished_at'] ?: $pull['started_at']) < time() - 30 * 60)) collect('brain');
        brain_outcomes();
        $step('Building the fact sheet');
        $facts = brain_facts();
        $save(['facts_json' => json_encode($facts)]);
        $step('Sent to Claude, waiting for the first words');
        if (!$facts['live_ads']) throw new BrainError('There are no live ads to judge right now.');
        $res = brain_call($facts, fn(int $chars, int $notes) => $step($chars ? 'Claude is writing the answer, ' . $chars . ' characters so far' : 'Claude is thinking' . ($notes ? ', ' . $notes . ' characters of notes so far' : '')));
        db(true); // the old connection has usually timed out by now
        $step('Checking the answer');
        $clean = brain_guard($res['output'], $facts);
        $clean['seconds'] = (int)round(microtime(true) - $t0);
        $now = date('Y-m-d H:i:s');
        foreach ($clean['ads'] as $c) upsert('content_tags', ['item_kind' => 'ad', 'item_id' => $c['ad_id'], 'pillar' => $c['pillar'], 'hook' => $c['hook'], 'topic' => $c['topic'], 'updated_at' => $now], ['item_kind', 'item_id']);
        foreach ($clean['stopped_ad_tags'] as $aid => $t) upsert('content_tags', ['item_kind' => 'ad', 'item_id' => (string)$aid, 'pillar' => $t['pillar'], 'hook' => $t['hook'], 'topic' => $t['topic'], 'updated_at' => $now], ['item_kind', 'item_id']);
        foreach ($clean['post_tags'] as $mid => $t) upsert('content_tags', ['item_kind' => 'media', 'item_id' => (string)$mid, 'pillar' => $t['pillar'], 'hook' => $t['hook'], 'topic' => $t['topic'], 'updated_at' => $now], ['item_kind', 'item_id']);
        $save(['model' => $res['model'], 'ok' => 1, 'tokens_in' => $res['tokens_in'], 'tokens_out' => $res['tokens_out'], 'cost_usd' => $res['cost_usd'], 'output_json' => json_encode($clean), 'message' => '']);
        $step('Done');
    } catch (Throwable $e) {
        try { db(true); } catch (Throwable $x) { /* the save below reports it */ }
        $save(['message' => $e->getMessage() . ' (after ' . (int)round(microtime(true) - $t0) . ' seconds)']);
        $step('Failed');
    }
    $done = true;
}

// Both halves in one go. Used by tests.
function brain_run(string $source = 'button'): array {
    $id = brain_start($source);
    brain_claim();
    brain_finish($id);
    $st = db()->prepare('SELECT ok, message FROM brain_runs WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!(int)$r['ok']) throw new BrainError((string)$r['message']);
    return ['run_id' => $id];
}

// Three finished days after a decision, records how the ad did before and after it.
function brain_outcomes(): void {
    $pdo = db();
    // Days before Meta credited follows to ads cannot be compared, so the "before" window never reaches back past that date.
    $from = $pdo->query('SELECT MIN(day) FROM ad_daily WHERE follows >= 20')->fetchColumn() ?: '2000-01-01';
    $sum = function (string $ad, string $a, string $b) use ($pdo) {
        $st = $pdo->prepare('SELECT COALESCE(SUM(spend),0) AS spend, COALESCE(SUM(follows),0) AS follows, COUNT(*) AS days FROM ad_daily WHERE ad_id = ? AND day BETWEEN ? AND ? AND spend > 0');
        $st->execute([$ad, $a, $b]);
        $r = $st->fetch();
        return ['days' => (int)$r['days'], 'spend' => r2($r['spend']), 'follows' => (int)$r['follows'], 'cost_per_follower' => per($r['spend'], $r['follows'])];
    };
    $st = $pdo->prepare("SELECT * FROM brain_decisions WHERE kind = 'ad' AND outcome_json IS NULL AND day <= ?");
    $st->execute([date('Y-m-d', strtotime('-4 days'))]);
    foreach ($st->fetchAll() as $d) {
        $before = $sum($d['item_id'], max($from, date('Y-m-d', strtotime($d['day'] . ' -2 days'))), $d['day']);
        $after = $sum($d['item_id'], date('Y-m-d', strtotime($d['day'] . ' +1 day')), date('Y-m-d', strtotime($d['day'] . ' +3 days')));
        $b = $before['cost_per_follower'];
        $a = $after['cost_per_follower'];
        if ($after['days'] === 0) $note = 'The ad did not run in the next 3 days.' . ($b !== null ? ' It was at ₹' . number_format($b, 2) . ' a follower.' : '');
        elseif ($a === null || $b === null) $note = 'Too few follows to compare.';
        elseif ($a <= $b * 0.9) $note = 'Followers got cheaper. ₹' . number_format($b, 2) . ' before, ₹' . number_format($a, 2) . ' after.';
        elseif ($a <= $b * 1.15) $note = 'Follower cost held. ₹' . number_format($b, 2) . ' before, ₹' . number_format($a, 2) . ' after.';
        else $note = 'Followers got costlier. ₹' . number_format($b, 2) . ' before, ₹' . number_format($a, 2) . ' after.';
        $good = $after['days'] === 0 ? null : ($a !== null && $b !== null ? $a <= $b * 1.15 : null);
        $pdo->prepare('UPDATE brain_decisions SET outcome_json = ?, outcome_at = ? WHERE id = ?')->execute([json_encode(['before' => $before, 'after' => $after, 'note' => $note, 'good' => $good]), date('Y-m-d H:i:s'), $d['id']]);
    }
}

function brain_decide(array $in): void {
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM brain_runs WHERE id = ? AND ok = 1');
    $st->execute([(int)($in['run_id'] ?? 0)]);
    $run = $st->fetch();
    if (!$run) throw new BrainError('That run was not found.');
    $out = json_decode($run['output_json'], true);
    $kind = (string)($in['kind'] ?? '');
    $id = (string)($in['item_id'] ?? '');
    $item = null;
    if ($kind === 'ad') foreach ($out['ads'] as $c) if ($c['ad_id'] === $id) $item = ['name' => $c['name'], 'action' => $c['action'], 'budget' => $c['budget_after'], 'ctx' => $c['numbers']];
    if ($kind === 'boost') foreach ($out['boost_next'] as $c) if ($c['media_id'] === $id) $item = ['name' => $c['name'], 'action' => 'boost', 'budget' => $c['daily_budget'], 'ctx' => ['views' => $c['views'], 'shares' => $c['shares']]];
    if ($kind === 'audience') foreach ($out['audience_changes'] as $c) if ($c['key'] === $id) $item = ['name' => $c['adset_name'] . '. ' . $c['change'], 'action' => 'change', 'budget' => 0, 'ctx' => []];
    if (!$item) throw new BrainError('That call was not found in the run.');
    $allowed = $kind === 'ad' ? AD_ACTIONS : [$item['action'], 'skip'];
    $final = strtolower(trim((string)($in['final_action'] ?? '')));
    if (!in_array($final, $allowed, true)) throw new BrainError('Pick one of ' . implode(', ', $allowed) . '.');
    $budget = max(0, min(100000, (int)($in['final_budget'] ?? 0)));
    if (in_array($final, ['stop', 'hold', 'wait', 'skip'], true)) $budget = 0;
    $agreed = $final === $item['action'] && ($budget === (int)$item['budget'] || $budget === 0 && !in_array($final, ['scale', 'cut'], true));
    $reason = trim((string)($in['reason'] ?? ''));
    if (!$agreed && $reason === '') throw new BrainError('Add a short reason when the team decides differently. The AI learns from it.');
    $pdo->prepare('DELETE FROM brain_decisions WHERE run_id = ? AND kind = ? AND item_id = ?')->execute([$run['id'], $kind, $id]);
    $pdo->prepare('INSERT INTO brain_decisions (run_id, day, kind, item_id, item_name, ai_action, ai_budget, final_action, final_budget, agreed, reason, decided_by, decided_at, context_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$run['id'], $run['day'], $kind, $id, substr($item['name'], 0, 250), $item['action'], (int)$item['budget'], $final, $budget, $agreed ? 1 : 0, substr($reason, 0, 1000),
            substr(trim((string)($in['by'] ?? '')) ?: 'Team', 0, 60), date('Y-m-d H:i:s'), json_encode($item['ctx'])]);
}

// Results grouped by kind of content. Built from saved tags and saved numbers, so it grows as months pass.
function brain_content_table(): array {
    $pdo = db();
    $from = $pdo->query('SELECT MIN(day) FROM ad_daily WHERE follows >= 20')->fetchColumn() ?: '2100-01-01';
    $g = [];
    $blank = ['ads' => 0, 'spend' => 0.0, 'follows' => 0, 'posts' => 0, 'views' => 0, 'shares' => 0];
    $st = $pdo->prepare("SELECT t.pillar, t.hook, COUNT(DISTINCT d.ad_id) AS ads, SUM(d.spend) AS spend, SUM(d.follows) AS follows FROM content_tags t JOIN ad_daily d ON d.ad_id = t.item_id WHERE t.item_kind = 'ad' AND d.day >= ? GROUP BY t.pillar, t.hook");
    $st->execute([$from]);
    foreach ($st as $r) { $k = $r['pillar'] . '|' . $r['hook']; $g[$k] = ($g[$k] ?? $blank); $g[$k]['ads'] = (int)$r['ads']; $g[$k]['spend'] = (float)$r['spend']; $g[$k]['follows'] = (int)$r['follows']; }
    foreach ($pdo->query("SELECT t.pillar, t.hook, COUNT(*) AS posts, SUM(COALESCE(m.views,0)) AS views, SUM(COALESCE(m.shares,0)) AS shares FROM content_tags t JOIN ig_media m ON m.media_id = t.item_id WHERE t.item_kind = 'media' GROUP BY t.pillar, t.hook") as $r) {
        $k = $r['pillar'] . '|' . $r['hook']; $g[$k] = ($g[$k] ?? $blank); $g[$k]['posts'] = (int)$r['posts']; $g[$k]['views'] = (int)$r['views']; $g[$k]['shares'] = (int)$r['shares'];
    }
    $out = [];
    foreach ($g as $k => $v) {
        [$pillar, $hook] = explode('|', $k);
        $out[] = ['pillar' => $pillar, 'hook' => $hook, 'ads' => $v['ads'], 'spend' => r2($v['spend']), 'follows' => $v['follows'], 'cost_per_follower' => per($v['spend'], $v['follows']),
            'posts' => $v['posts'], 'views_per_post' => $v['posts'] ? (int)round($v['views'] / $v['posts']) : null, 'shares_per_post' => $v['posts'] ? round($v['shares'] / $v['posts'], 1) : null];
    }
    usort($out, fn($a, $b) => [$a['cost_per_follower'] ?? 9999, -$a['follows']] <=> [$b['cost_per_follower'] ?? 9999, -$b['follows']]);
    return $out;
}

function brain_state(): array {
    $pdo = db();
    $sec = brain_secret();
    $run = $pdo->query('SELECT id, run_at, day, source, model, tokens_in, tokens_out, cost_usd, output_json FROM brain_runs WHERE ok = 1 ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    $startedAt = $pdo->query("SELECT run_at FROM brain_runs WHERE message = 'Running' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: null;
    $fail = $pdo->query('SELECT run_at, message FROM brain_runs ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    $running = false;
    if ($fail && $fail['message'] === 'Running') {
        if (strtotime($fail['run_at']) > time() - BRAIN_STALE_SECONDS) { $running = true; $fail = null; }
        else $fail['message'] = 'The run did not finish. Press Run now again.';
    }
    $decided = [];
    if ($run) {
        $st = $pdo->prepare('SELECT kind, item_id, final_action, final_budget, agreed, reason, decided_by, decided_at FROM brain_decisions WHERE run_id = ?');
        $st->execute([$run['id']]);
        foreach ($st as $d) $decided[$d['kind'] . ':' . $d['item_id']] = $d;
    }
    $log = [];
    foreach ($pdo->query('SELECT day, kind, item_name, ai_action, ai_budget, final_action, final_budget, agreed, reason, decided_by, outcome_json FROM brain_decisions ORDER BY decided_at DESC LIMIT 40') as $d) {
        $o = $d['outcome_json'] ? json_decode($d['outcome_json'], true) : null;
        $log[] = ['day' => $d['day'], 'kind' => $d['kind'], 'item' => $d['item_name'], 'ai_action' => $d['ai_action'], 'ai_budget' => (int)$d['ai_budget'], 'final_action' => $d['final_action'], 'final_budget' => (int)$d['final_budget'],
            'agreed' => (bool)$d['agreed'], 'reason' => $d['reason'], 'by' => $d['decided_by'], 'result' => $o['note'] ?? null, 'good' => $o['good'] ?? null];
    }
    $s = $pdo->query('SELECT COUNT(*) AS n, COALESCE(SUM(agreed),0) AS agreed FROM brain_decisions')->fetch();
    $good = 0; $bad = 0;
    foreach ($pdo->query('SELECT outcome_json FROM brain_decisions WHERE outcome_json IS NOT NULL') as $d) { $o = json_decode($d['outcome_json'], true); if (($o['good'] ?? null) === true) $good++; elseif (($o['good'] ?? null) === false) $bad++; }
    $st = $pdo->prepare('SELECT COUNT(*) FROM brain_runs WHERE day = ?');
    $st->execute([date('Y-m-d')]);
    return [
        'has_key' => !empty($sec['key']) || (bool)getenv('MS_CLAUDE_MOCK'), 'has_pin' => !empty($sec['pin_hash']), 'running' => $running, 'step' => $running ? (kv_get('brain_progress')['step'] ?? null) : null, 'step_age' => $running && !empty(kv_get('brain_progress')['at']) ? time() - strtotime(kv_get('brain_progress')['at']) : null, 'test' => kv_get('brain_test'), 'worker_ok' => (int)kv_get('brain_worker_seen', 0) > time() - 180, 'daily_on' => (bool)kv_get('brain_daily_on', false), 'running_seconds' => $running && $startedAt ? time() - strtotime($startedAt) : null,
        'run' => $run ? ['id' => (int)$run['id'], 'run_at' => $run['run_at'], 'day' => $run['day'], 'source' => $run['source'], 'model' => $run['model'], 'cost_usd' => (float)$run['cost_usd'], 'tokens_in' => (int)$run['tokens_in'], 'tokens_out' => (int)$run['tokens_out'], 'output' => json_decode($run['output_json'], true)] : null,
        'last_error' => $fail && $fail['message'] !== '' && (!$run || $fail['run_at'] > $run['run_at']) ? ['at' => $fail['run_at'], 'message' => $fail['message']] : null,
        'decided' => $decided, 'log' => $log,
        'score' => ['decisions' => (int)$s['n'], 'agreed' => (int)$s['agreed'], 'turned_out_well' => $good, 'turned_out_badly' => $bad],
        'content' => brain_content_table(), 'playbook' => brain_playbook(), 'runs_today' => (int)$st->fetchColumn(), 'runs_per_day' => BRAIN_RUNS_PER_DAY,
        'actions' => AD_ACTIONS, 'review' => review_state(),
    ];
}

// ---------- Playbook review: the playbook improves from the team's decisions, with the team approving every change ----------

const REVIEW_DAY_CHOICES = [0, 1, 3, 5, 7]; // 0 means off
const REVIEWS_PER_DAY = 3;

function playbook_lines(string $text): array {
    return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $text)), fn($l) => $l !== ''));
}

// Saves a new playbook and keeps the old one in the history.
function playbook_save(string $text, string $source, string $note): void {
    $text = trim($text);
    if (strlen($text) > 6000) throw new BrainError('Keep the playbook under 6,000 characters.');
    if ($text === '') throw new BrainError('The playbook cannot be empty.');
    $before = brain_playbook();
    if ($before === $text) return;
    db()->prepare('INSERT INTO playbook_history (changed_at, source, note, before_text, after_text) VALUES (?,?,?,?,?)')->execute([date('Y-m-d H:i:s'), $source, substr($note, 0, 250), $before, $text]);
    kv_set('brain_playbook', $text);
}

function review_days(): int {
    $d = kv_get('brain_review_days');
    return in_array($d, REVIEW_DAY_CHOICES, true) ? $d : 1; // daily to begin with, as the team asked
}

// A review is due when the chosen number of days has passed and the team has logged something new since the last one.
function review_due(): bool {
    $days = review_days();
    if ($days === 0) return false;
    $pdo = db();
    $last = $pdo->query('SELECT run_at FROM brain_reviews WHERE ok = 1 ORDER BY id DESC LIMIT 1')->fetchColumn();
    if ($last && substr($last, 0, 10) > date('Y-m-d', strtotime("-$days days"))) return false;
    $st = $pdo->prepare('SELECT COUNT(*) FROM brain_decisions WHERE decided_at > ?');
    $st->execute([$last ?: '2000-01-01 00:00:00']);
    return (int)$st->fetchColumn() > 0;
}

function review_schema(): array {
    $str = ['type' => 'string'];
    return ['type' => 'object', 'additionalProperties' => false, 'required' => ['summary', 'suggestions'], 'properties' => [
        'summary' => $str,
        'suggestions' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
            'required' => ['current_line', 'proposed_line', 'why', 'evidence', 'decisions_supporting'],
            'properties' => ['current_line' => $str, 'proposed_line' => $str, 'why' => $str, 'evidence' => $str, 'decisions_supporting' => ['type' => 'integer']]]],
    ]];
}

function review_system(): string {
    return implode("\n", [
        'You look after the playbook of the MySootra AI Ads Engine. The playbook is a short list of plain lines that tells the engine how the team wants ad calls made.',
        'You get the current playbook, the calls the engine made, what the team decided instead, the team\'s reasons, and how each decision turned out 3 days later.',
        'Your job is to suggest changes to the playbook so that future calls match how the team really decides, where the results back it up. The team will accept, edit or reject each suggestion. Nothing changes without them.',
        '',
        'Rules:',
        '- An empty list of suggestions is a good answer. Suggest only when the evidence is real: the same kind of override more than once, or a clear rule the team wrote in a reason.',
        '- One decision with no stated rule is not a pattern. Say in the summary that you are watching it.',
        '- Do not turn a team habit into a rule if it turned out badly. If the team\'s overrides led to costlier followers, say so in the summary.',
        '- Where the team agreed with the engine and it turned out well, that line of the playbook is working. Leave it alone.',
        '- current_line must be an exact copy of one line from playbook_lines, or an empty string to add a new line.',
        '- proposed_line is the full new line, in the same plain style as the others, starting with a short label and a full stop. One line only.',
        '- At most 3 suggestions. Do not repeat anything in rejected_suggestions unless new decisions support it, and say what is new. Do not repeat anything in open_suggestions.',
        '- Stay with how to judge ads, budgets, audiences and content. Never suggest anything about changing the ad account automatically, access, PINs or run limits.',
        '- evidence names the decisions: the ad, the date, what the engine said, what the team did, and the result if there is one. decisions_supporting is how many decisions back the suggestion.',
        '- why is one or two sentences on what would be different in future calls.',
        '- summary is 1 to 3 sentences on what you looked at and what you found. Short sentences, everyday words, no jargon, no em dashes.',
    ]);
}

// Runs one review. Called by the worker, never from a web request.
function brain_review(string $source = 'auto'): int {
    @set_time_limit(PHP_SAPI === 'cli' ? 0 : 340);
    $pdo = db();
    $st = $pdo->prepare('SELECT COUNT(*) FROM brain_reviews WHERE run_at >= ?');
    $st->execute([date('Y-m-d 00:00:00')]);
    $today = (int)$st->fetchColumn();
    $st->closeCursor(); // nothing may stay open on this connection, a fresh one is opened after the wait for Claude
    unset($st);
    if ($today >= REVIEWS_PER_DAY) throw new BrainError('The playbook has already been reviewed ' . REVIEWS_PER_DAY . ' times today. That is the daily limit.');
    brain_outcomes();
    $decisions = [];
    foreach ($pdo->query('SELECT * FROM brain_decisions ORDER BY decided_at DESC LIMIT 60') as $d) {
        $o = $d['outcome_json'] ? json_decode($d['outcome_json'], true) : null;
        $decisions[] = ['date' => $d['day'], 'kind' => $d['kind'], 'item' => $d['item_name'],
            'engine_said' => trim($d['ai_action'] . ($d['ai_budget'] ? ' to ₹' . $d['ai_budget'] : '')), 'team_did' => trim($d['final_action'] . ($d['final_budget'] ? ' to ₹' . $d['final_budget'] : '')),
            'agreed' => (bool)$d['agreed'], 'team_reason' => (string)$d['reason'], 'numbers_at_the_time' => $d['context_json'] ? json_decode($d['context_json'], true) : null,
            'result_after_3_days' => $o['note'] ?? 'not in yet', 'turned_out_well' => $o['good'] ?? null];
    }
    $pdo->prepare("INSERT INTO brain_reviews (run_at, source, ok, decisions_read, message) VALUES (?, ?, 0, ?, 'Running')")->execute([date('Y-m-d H:i:s'), $source, count($decisions)]);
    $id = (int)$pdo->lastInsertId();
    $save = function (array $f) use ($id) {
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
        db(true)->prepare("UPDATE brain_reviews SET $set WHERE id = ?")->execute(array_merge(array_values($f), [$id]));
    };
    try {
        if (!$decisions) throw new BrainError('There are no logged decisions to learn from yet.');
        $lines = playbook_lines(brain_playbook());
        $sug = fn(string $status) => array_map(fn($r) => ['current_line' => $r['current_line'], 'proposed_line' => $r['proposed_line'], 'date' => substr($r['created_at'], 0, 10)],
            $pdo->query("SELECT current_line, proposed_line, created_at FROM playbook_suggestions WHERE status = '$status' ORDER BY id DESC LIMIT 20")->fetchAll());
        $input = ['today' => date('Y-m-d'), 'playbook_lines' => $lines, 'decisions' => $decisions, 'open_suggestions' => $sug('open'), 'rejected_suggestions' => $sug('rejected')];
        $res = claude_json(review_system(), "Playbook and decisions:\n" . json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), review_schema());
        db(true); // the old connection has usually timed out by now
        $known = [];
        foreach (db()->query("SELECT proposed_line FROM playbook_suggestions WHERE status IN ('open', 'rejected')") as $r) $known[trim($r['proposed_line'])] = true;
        $kept = 0;
        foreach ((array)($res['output']['suggestions'] ?? []) as $x) {
            $cur = trim((string)($x['current_line'] ?? ''));
            $new = trim(preg_replace('/\s+/u', ' ', (string)($x['proposed_line'] ?? '')));
            // Checks in code: the line being replaced must exist, the new line must be new, short, and one we have not already seen.
            if ($new === '' || strlen($new) > 500 || $new === $cur || isset($known[$new]) || $kept >= 3) continue;
            if ($cur !== '' && !in_array($cur, $lines, true)) continue;
            db()->prepare('INSERT INTO playbook_suggestions (review_id, created_at, current_line, proposed_line, why, evidence, decisions_supporting) VALUES (?,?,?,?,?,?,?)')
                ->execute([$id, date('Y-m-d H:i:s'), $cur, $new, substr((string)($x['why'] ?? ''), 0, 1000), substr((string)($x['evidence'] ?? ''), 0, 1500), max(0, (int)($x['decisions_supporting'] ?? 0))]);
            $known[$new] = true;
            $kept++;
        }
        $save(['ok' => 1, 'model' => $res['model'], 'tokens_in' => $res['tokens_in'], 'tokens_out' => $res['tokens_out'], 'cost_usd' => $res['cost_usd'], 'summary' => substr((string)($res['output']['summary'] ?? ''), 0, 1500), 'message' => '']);
    } catch (Throwable $e) {
        $save(['message' => $e->getMessage()]);
    }
    return $id;
}

// The team's answer to one suggestion.
function suggestion_decide(array $in): void {
    $pdo = db();
    $st = $pdo->prepare("SELECT * FROM playbook_suggestions WHERE id = ? AND status = 'open'");
    $st->execute([(int)($in['id'] ?? 0)]);
    $s = $st->fetch();
    if (!$s) throw new BrainError('That suggestion is not open any more.');
    $what = (string)($in['what'] ?? '');
    $final = '';
    if ($what === 'accept') {
        $final = trim(preg_replace('/\s+/u', ' ', (string)($in['line'] ?? ''))) ?: trim($s['proposed_line']);
        if (strlen($final) > 500) throw new BrainError('Keep the line under 500 characters.');
        $lines = playbook_lines(brain_playbook());
        $cur = trim((string)$s['current_line']);
        if ($cur === '') $lines[] = $final;
        else {
            $i = array_search($cur, $lines, true);
            if ($i === false) throw new BrainError('The line this suggestion wanted to replace is no longer in the playbook. Reject it, or edit the playbook by hand.');
            $lines[$i] = $final;
        }
        playbook_save(implode("\n", $lines), 'suggestion', $cur === '' ? 'Added a line' : 'Changed a line');
    } elseif ($what !== 'reject') throw new BrainError('Choose accept or reject.');
    $status = $what === 'reject' ? 'rejected' : ($final === trim($s['proposed_line']) ? 'accepted' : 'edited');
    $pdo->prepare('UPDATE playbook_suggestions SET status = ?, final_line = ?, decided_by = ?, decided_at = ? WHERE id = ?')->execute([$status, $final, 'Team', date('Y-m-d H:i:s'), $s['id']]);
}

function playbook_restore(int $historyId): void {
    $st = db()->prepare('SELECT before_text FROM playbook_history WHERE id = ?');
    $st->execute([$historyId]);
    $text = $st->fetchColumn();
    if ($text === false) throw new BrainError('That version was not found.');
    playbook_save((string)$text, 'restore', 'Went back to an earlier version');
}

function review_state(): array {
    $pdo = db();
    $last = $pdo->query('SELECT run_at, source, ok, model, cost_usd, decisions_read, summary, message FROM brain_reviews ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    $queued = (int)kv_get('brain_review_queued', 0) > time() - BRAIN_STALE_SECONDS;
    $running = $queued || ($last && $last['message'] === 'Running' && strtotime($last['run_at']) > time() - BRAIN_STALE_SECONDS);
    $hist = [];
    foreach ($pdo->query('SELECT id, changed_at, source, note, before_text, after_text FROM playbook_history ORDER BY id DESC LIMIT 12') as $h) {
        $b = playbook_lines((string)$h['before_text']);
        $a = playbook_lines((string)$h['after_text']);
        $hist[] = ['id' => (int)$h['id'], 'at' => $h['changed_at'], 'source' => $h['source'], 'note' => $h['note'], 'removed' => array_values(array_diff($b, $a)), 'added' => array_values(array_diff($a, $b))];
    }
    return [
        'days' => review_days(), 'choices' => REVIEW_DAY_CHOICES, 'running' => (bool)$running, 'due' => review_due(),
        'last' => $last && $last['message'] !== 'Running' ? ['at' => $last['run_at'], 'ok' => (bool)$last['ok'], 'cost_usd' => (float)$last['cost_usd'], 'decisions_read' => (int)$last['decisions_read'], 'summary' => (string)$last['summary'], 'message' => (string)$last['message']] : null,
        'open' => $pdo->query("SELECT id, created_at, current_line, proposed_line, why, evidence, decisions_supporting FROM playbook_suggestions WHERE status = 'open' ORDER BY id")->fetchAll(),
        'decided' => $pdo->query("SELECT id, status, current_line, proposed_line, final_line, decided_at FROM playbook_suggestions WHERE status <> 'open' ORDER BY decided_at DESC LIMIT 8")->fetchAll(),
        'history' => $hist,
    ];
}
