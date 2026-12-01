<?php
/**
 * GF04 能力地图 APP：配置入口总览
 * 开发文档：docs/能力地图APP-开发文档-20261122.md
 * 能力清单唯一真源：docs/能力地图-类FDL.md（本文件不复制能力描述）
 */
require_once __DIR__ . '/../config/feature_entries.php';

if (!function_exists('cpe_h')) {
    function cpe_h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}

/** 只读统计：表缺失返回 null，绝不用 0 冒充 */
if (!function_exists('cpe_stats')) {
    function cpe_stats(): array
    {
        $tables = [
            'tasks' => 'etl_task', 'sources' => 'data_source', 'events' => 'etl_task_event',
            'dq_issues' => 'dq_issue', 'lineage' => 'data_lineage', 'catalog' => 'table_catalog_snapshot',
            'publishes' => 'etl_publish_log', 'apis' => 'api_registry', 'mcp_apps' => 'mcp_app',
            'recycles' => 'recycle_bin',
        ];
        $out = [];
        try { $pdo = Database::pdo(); } catch (Throwable $e) { $pdo = null; }
        foreach ($tables as $key => $table) {
            $out[$key] = null;
            if (!$pdo) { continue; }
            try { $out[$key] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(); }
            catch (Throwable $e) { $out[$key] = null; }
        }
        return $out;
    }
}

if ($method === 'GET' && $path === '/api/capability/overview') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'stats' => cpe_stats(), 'generated_at' => date('Y-m-d H:i:s')]);
}

if ($method === 'GET' && $path === '/capability-console') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    $map = feature_map_items();
    $stats = cpe_stats();
    $items = $map['items'];
    $groups = $map['groups'];
    $counts = ['L0' => 0, 'L1' => 0, 'L2' => 0, 'L3' => 0, 'L4' => 0, 'L5' => 0];
    foreach ($items as $it) { if (isset($counts[$it['level']])) { $counts[$it['level']]++; } }
    $statLabels = [
        'tasks' => ['ETL 任务', '🧩'], 'sources' => ['数据源', '🔗'], 'events' => ['节点事件', '📜'],
        'dq_issues' => ['质量问题', '⚠️'], 'lineage' => ['血缘记录', '🧬'], 'catalog' => ['表结构快照', '🗂️'],
        'publishes' => ['发布记录', '🚀'], 'apis' => ['API 接口', '🔌'], 'mcp_apps' => ['MCP 应用', '🤖'],
        'recycles' => ['回收站', '♻️'],
    ];
    ?>
<!doctype html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<title>能力地图 · 铸实</title>
<style>
body{font-family:-apple-system,"Microsoft YaHei",sans-serif;margin:0;padding:18px 22px;background:#f5f7fa;color:#1f2733;font-size:14px}
h1{font-size:19px;margin:0 0 4px}.sub{color:#6b7280;font-size:12px;margin-bottom:14px;line-height:1.7}
.card{background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:14px 16px;margin-bottom:12px}
.stat-grid{display:grid;grid-template-columns:repeat(10,minmax(0,1fr));gap:8px}
.stat{border:1px solid #e3e8ef;border-radius:7px;background:#f8fafc;padding:9px 7px;text-align:center}
.stat b{display:block;font-size:17px;color:#1d4ed8}.stat span{font-size:11px;color:#6b7280}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.fbtn{border:1px solid #d7dde6;background:#fff;border-radius:6px;padding:6px 12px;cursor:pointer;font-size:12px}
.fbtn.on{background:#2563eb;color:#fff;border-color:#2563eb}
.filters input,.filters select{border:1px solid #cbd5e1;border-radius:6px;padding:6px 9px;font-size:12px;font-family:inherit}
.filters input{min-width:190px}
.grp-title{font-size:14px;font-weight:700;margin:16px 0 9px;color:#1e3a8a;border-left:3px solid #2563eb;padding-left:8px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:9px}
.item{border:1px solid #e3e8ef;border-radius:7px;background:#fff;padding:10px 11px;display:flex;flex-direction:column;gap:6px}
.item:hover{border-color:#93c5fd;box-shadow:0 2px 8px rgba(37,99,235,.08)}
.itop{display:flex;align-items:center;gap:7px}.ino{font-family:Consolas,monospace;font-size:12px;color:#64748b;background:#f1f5f9;border-radius:4px;padding:1px 6px}
.iname{font-weight:600;font-size:13px;flex:1}
.lv{border-radius:9px;padding:1px 7px;font-size:11px;font-weight:700;color:#fff}
.lv.L0{background:#dc2626}.lv.L1{background:#ea580c}.lv.L2{background:#2563eb}.lv.L3{background:#16a34a}.lv.L4{background:#7c3aed}.lv.L5{background:#0891b2}
.ievi{font-size:11px;color:#64748b;line-height:1.55;word-break:break-all;max-height:52px;overflow:hidden}
.ibottom{display:flex;gap:8px;align-items:center;margin-top:2px}
.entry{border:1px solid #2563eb;background:#eff6ff;color:#1d4ed8;border-radius:5px;padding:4px 9px;font-size:11px;cursor:pointer}
.entry:hover{background:#2563eb;color:#fff}
.none{font-size:11px;color:#9ca3af}
.tag{font-size:11px;color:#6b7280;background:#f1f5f9;border-radius:4px;padding:1px 6px}
.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:12px;border-radius:7px}
.legend{font-size:11px;color:#9ca3af;line-height:1.7}
.empty{padding:24px;text-align:center;color:#9ca3af}
</style></head><body>
<h1>🗺️ 能力地图 <span class="tag">GF04</span></h1>
<div class="sub">已开发能力总览 · 唯一真源 <code>docs/能力地图-类FDL.md</code>（<?= count($items) ?> 项）　点击卡片右下角入口直达配置台　|　等级：<?php foreach ($counts as $lv => $n): ?> <b><?= $lv ?></b>=<?= $n ?><?php endforeach; ?></div>

<div class="card"><div class="stat-grid" id="stats">
<?php foreach ($statLabels as $key => $lab): $v = $stats[$key] ?? null; ?>
  <div class="stat" title="<?= cpe_h($lab[0]) ?>（<?= cpe_h($key) ?>）"><b><?= $v === null ? '—' : (int) $v ?></b><span><?= $lab[1] ?> <?= cpe_h($lab[0]) ?></span></div>
<?php endforeach; ?>
</div></div>

<div class="card">
  <div class="filters">
    <button class="fbtn on" data-group="">全部（<?= count($items) ?>）</button>
<?php foreach ($groups as $g): $n = count(array_filter($items, fn($x) => $x['group'] === $g)); ?>
    <button class="fbtn" data-group="<?= cpe_h($g) ?>"><?= cpe_h($g) ?>（<?= $n ?>）</button>
<?php endforeach; ?>
    <span style="flex:1"></span>
    <select id="lvFilter"><option value="">全部等级</option><?php foreach ($counts as $lv => $n): ?><option value="<?= $lv ?>"><?= $lv ?>（<?= $n ?>）</option><?php endforeach; ?></select>
    <input id="kw" placeholder="搜索能力 / 编号 / 证据">
    <button class="fbtn" id="reset">重置</button>
  </div>
  <div id="list">
<?php if ($map['error'] !== ''): ?>
    <div class="err">能力地图解析失败：<?= cpe_h($map['error']) ?>。请检查文档格式，不要用旧清单冒充。</div>
<?php else: foreach ($groups as $g): $gi = array_values(array_filter($items, fn($x) => $x['group'] === $g)); ?>
    <div class="grp" data-group="<?= cpe_h($g) ?>">
      <div class="grp-title"><?= cpe_h($g) ?> · <?= count($gi) ?> 项</div>
      <div class="grid">
<?php foreach ($gi as $it): $en = feature_entry($it['no']); ?>
        <div class="item" data-no="<?= cpe_h($it['no']) ?>" data-lv="<?= cpe_h($it['level']) ?>" data-text="<?= cpe_h($it['no'] . ' ' . $it['name'] . ' ' . $it['evidence']) ?>">
          <div class="itop"><span class="ino"><?= cpe_h($it['no']) ?></span><span class="iname"><?= cpe_h($it['name']) ?></span><span class="lv <?= cpe_h($it['level']) ?>"><?= cpe_h($it['level']) ?></span></div>
          <div class="ievi" title="<?= cpe_h($it['evidence']) ?>"><?= cpe_h($it['evidence']) ?></div>
          <div class="ibottom"><span class="tag"><?= cpe_h($it['basis']) ?></span><span style="flex:1"></span>
<?php if ($en): ?>
            <button class="entry" data-app="<?= cpe_h($en['app']) ?>" data-url="<?= cpe_h($en['url']) ?>"><?= cpe_h($en['label']) ?> →</button>
<?php else: ?>
            <span class="none">无配置入口（L0 / 规划中）</span>
<?php endif; ?>
          </div>
        </div>
<?php endforeach; ?>
      </div>
    </div>
<?php endforeach; endif; ?>
    <div class="empty" id="empty" hidden>没有匹配的能力项</div>
  </div>
  <div class="legend" style="margin-top:12px">
    L0 缺失 · L1 手工 · L2 可配置 · L3 可编排 · L4 可观测 · L5 自治。
    ⚠️ CDC（1.6）与分区/存储过程（1.7）经环境实测维持 L0，不假实现；算子库（2.3）维持 L1。等级升级必须有判据 PASS。
  </div>
</div>
<script>
(function(){
  var group='', lv='', kw='';
  function apply(){
    var shown=0;
    document.querySelectorAll('.grp').forEach(function(g){
      var gc=0;
      g.querySelectorAll('.item').forEach(function(it){
        var okG=(group===''||g.getAttribute('data-group')===group);
        var okL=(lv===''||it.getAttribute('data-lv')===lv);
        var okK=(kw===''||(it.getAttribute('data-text')||'').toLowerCase().indexOf(kw)>=0);
        var ok=okG&&okL&&okK; it.style.display=ok?'':'none'; if(ok){gc++;shown++;}
      });
      g.style.display=gc?'':'none';
    });
    var em=document.getElementById('empty'); if(em) em.hidden=shown>0;
  }
  document.querySelectorAll('.fbtn[data-group]').forEach(function(b){
    b.onclick=function(){document.querySelectorAll('.fbtn[data-group]').forEach(function(x){x.classList.remove('on');});b.classList.add('on');group=b.getAttribute('data-group')||'';apply();};
  });
  var s=document.getElementById('lvFilter'); if(s) s.onchange=function(){lv=s.value||'';apply();};
  var k=document.getElementById('kw'); if(k) k.oninput=function(){kw=(k.value||'').trim().toLowerCase();apply();};
  var r=document.getElementById('reset'); if(r) r.onclick=function(){group='';lv='';kw='';if(s)s.value='';if(k)k.value='';document.querySelectorAll('.fbtn[data-group]').forEach(function(x,i){x.classList.toggle('on',i===0);});apply();};
  document.querySelectorAll('button.entry').forEach(function(b){
    b.onclick=function(){
      var app=b.getAttribute('data-app'), url=b.getAttribute('data-url');
      if(window.parent && window.parent!==window && typeof window.parent.openTabByCode==='function'){ window.parent.openTabByCode(app,url); }
      else { window.location.href=url; }
    };
  });
  /* 统计数字只作为参考快照，失败时保留服务端渲染值，不把 0 冒充真实数据 */
  fetch('/api/capability/overview').then(function(r){return r.json();}).then(function(j){
    if(!j.ok||!j.stats) return;
    Object.keys(j.stats).forEach(function(key){
      var el=document.querySelector('#stats .stat[title]');
      var box=[].slice.call(document.querySelectorAll('#stats .stat')).find(function(x){return (x.getAttribute('title')||'').indexOf('（'+key+'）')>=0;});
      if(box&&j.stats[key]!==null) box.querySelector('b').textContent=j.stats[key];
    });
  }).catch(function(){});
})();
</script>
</body></html>
<?php
    exit;
}
