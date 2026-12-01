<?php
/* GF01 数据开发台页面（类 FDL 配置管理） */
if ($method === 'GET' && $path === '/fdl-console') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    ?>
<!doctype html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<link rel="stylesheet" href="/assets/dag-designer.css?v=<?php echo (int) @filemtime(__DIR__ . '/../assets/dag-designer.css'); ?>">
<script src="/assets/dag-designer.js?v=<?php echo (int) @filemtime(__DIR__ . '/../assets/dag-designer.js'); ?>"></script>
<title>数据开发台 · 铸实</title>
<style>
body{font-family:-apple-system,"Microsoft YaHei",sans-serif;margin:0;padding:18px 22px;background:#f5f7fa;color:#1f2733;font-size:14px}
h1{font-size:19px;margin:0 0 4px}.sub{color:#6b7280;font-size:12px;margin-bottom:14px}
.tabs{display:flex;gap:6px;margin-bottom:12px}
.tab{padding:7px 16px;border:1px solid #d7dde6;background:#fff;border-radius:6px;cursor:pointer}
.tab.on{background:#2563eb;color:#fff;border-color:#2563eb}
.pane{display:none;background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:16px}
.pane.on{display:block}
table{border-collapse:collapse;width:100%;font-size:13px}th,td{border:1px solid #e3e8ef;padding:7px 9px;text-align:left;vertical-align:top}
th{background:#f3f6fb;font-weight:600}tr:hover td{background:#fafcff}
.btn{border:1px solid #2563eb;background:#2563eb;color:#fff;padding:5px 12px;border-radius:5px;cursor:pointer;font-size:12px}
.btn.ghost{background:#fff;color:#2563eb}.btn.danger{background:#fff;color:#dc2626;border-color:#dc2626}
.btn.sm{padding:3px 8px;font-size:11px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:8px 0}
input,select,textarea{border:1px solid #cbd5e1;border-radius:5px;padding:6px 8px;font-size:13px;font-family:inherit}
input[type=text]{min-width:120px}textarea{width:100%;min-height:110px;font-family:Consolas,monospace;font-size:12px}
label{font-size:12px;color:#4b5563}label b{display:block;margin-bottom:3px;color:#1f2733}
.form{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;background:#f8fafc;border:1px solid #e3e8ef;border-radius:6px;padding:12px;margin-bottom:12px}
.form .wide{grid-column:1/-1}
.tag{display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px;background:#eef2ff;color:#3730a3}
.tag.on{background:#dcfce7;color:#166534}.tag.off{background:#fee2e2;color:#991b1b}
.hint{color:#9ca3af;padding:12px;text-align:center}
pre{margin:0;font-size:11px;white-space:pre-wrap;word-break:break-all;max-width:420px}
</style></head><body>
<h1>🧩 数据开发台 <span class="tag">GF01 · 类 FDL</span></h1>
<div class="sub">数据源注册 · ETL 任务/DAG 配置 · 质量断言 · 运行监控 —— 配置写入即生效，执行仍由 CLI/zTasker 触发</div>
<div class="tabs">
  <div class="tab on" data-p="sources">数据源</div>
  <div class="tab" data-p="tasks">任务 / DAG</div>
  <div class="tab" data-p="designer">画布设计</div>
  <div class="tab" data-p="dq">质量断言</div>
  <div class="tab" data-p="runs">运行监控</div>
</div>

<div class="pane on" id="sources">
  <div class="form">
    <label><b>编码 code</b><input id="s-code" type="text" placeholder="SAP_ODATA"></label>
    <label><b>名称</b><input id="s-name" type="text" placeholder="SAP 产品主数据"></label>
    <label><b>类型（7 类）</b><select id="s-type"><option value="restful">RESTful API</option><option value="odata">OData</option><option value="pgsql">PostgreSQL</option><option value="sqlite">SQLite</option><option value="mssql">SQL Server</option><option value="mysql">MySQL</option><option value="mongo">MongoDB</option></select></label>
    <label><b>驱动（随类型自动填）</b><select id="s-driver"><option>restful</option><option>odata</option><option>pgsql</option><option>sqlite</option><option>mssql</option><option>mysql</option><option>mongo</option><option>sap_odata</option><option>rest_api</option><option>db_table</option><option>file_csv</option><option>from_raw</option></select></label>
    <label><b>凭据引用段/键</b><input id="s-ref" type="text" placeholder="pgsql / ZS_SAP_BASE_URL（不填明文）"></label>
    <label><b>基础 URL / 路径</b><input id="s-url" type="text" placeholder="https://... 或 D:/..."></label>
    <label class="wide"><b>类型配置 JSON</b><textarea id="s-config" style="min-height:76px" placeholder='{"table":"public.xxx"}'></textarea></label>
    <label class="wide"><b>备注</b><input id="s-note" type="text" style="width:96%"></label>
  </div>
  <div class="row"><button class="btn" id="s-save">保存数据源</button><span class="hint" id="s-msg"></span></div>
  <table><thead><tr><th>code</th><th>名称</th><th>类型</th><th>驱动</th><th>状态</th><th>最近测试</th><th>操作</th></tr></thead><tbody id="s-body"></tbody></table>
</div>

<div class="pane" id="tasks">
  <div class="form">
    <label><b>任务 code</b><input id="t-code" type="text" placeholder="JOB_PRODUCT_SYNC"></label>
    <label><b>名称</b><input id="t-name" type="text"></label>
    <label><b>数据源 ID</b><input id="t-sid" type="text" placeholder="0=无"></label>
    <label><b>触发方式</b><select id="t-trigger"><option>manual</option><option>cron</option><option>event</option></select></label>
    <label><b>cron</b><input id="t-cron" type="text" placeholder="0 2 * * *"></label>
    <label><b>状态</b><select id="t-status"><option>draft</option><option>active</option><option>disabled</option></select></label>
    <label class="wide"><b>DAG 步骤 JSON</b><textarea id="t-steps">[
  {"seq":1,"type":"extract","name":"抽取","config":{"connector":"sap_odata","service":"API_PRODUCT_SRV","entity":"A_Product"}},
  {"seq":2,"type":"raw_land","name":"落原始层","config":{"source_code":"SAP_A_PRODUCT","biz_key_field":"Product"},"depends_on":[1]},
  {"seq":3,"type":"transform","name":"转换","config":{},"depends_on":[2]},
  {"seq":4,"type":"load","name":"落主数据","config":{"table":"product_master","pk":"Product","mode":"upsert"},"depends_on":[3]}
]</textarea></label>
  </div>
  <div class="row"><button class="btn" id="t-save">保存任务</button><button class="btn ghost" id="t-run">立即运行</button><button class="btn ghost" id="t-load-canvas">载入画布</button><button class="btn ghost" id="t-sched-on">启用调度</button><button class="btn ghost" id="t-sched-off">停用调度</button><span class="hint" id="t-msg"></span></div>
  <table><thead><tr><th>code</th><th>名称</th><th>版本</th><th>状态</th><th>步骤数</th><th>操作</th></tr></thead><tbody id="t-body"></tbody></table>
  <div id="t-detail" style="margin-top:12px"></div>
</div>

<div class="pane" id="designer">
  <div class="sub" style="margin:0 0 10px">画布式开发：左侧选组件 → 中间拖动排布 → 右侧改属性/连线 → 保存回写 etl_step，执行层零改动</div>
  <div class="dag-wrap">
    <div class="dag-panel"><h3>组件面板</h3><div class="dag-palette" id="dagPalette"></div></div>
    <div class="dag-panel dag-canvas-panel">
      <div class="dag-toolbar">
        <button class="btn sm" id="dagLoad">从任务 JSON 载入</button>
        <button class="btn sm" id="dagSave">保存画布</button>
        <button class="btn sm ghost" id="dagLayout">自动布局</button>
        <button class="btn sm ghost" id="dagSample">SAP 样例</button>
        <button class="btn sm ghost" id="dagLinkMgr">连线管理</button>
        <button class="btn sm ghost" id="dagCancelLink">取消连线</button>
        <button class="btn sm ghost" id="dagParams">任务参数</button>
        <button class="btn sm ghost" id="dagVersions">版本管理</button>
        <button class="btn sm" id="dagPublish">发布</button>
        <button class="btn sm danger" id="dagClear">清空</button>
        <span class="hint" id="dagStatus">就绪</span>
      </div>
      <div class="dag-canvas" id="dagCanvas">
        <svg id="dagEdges" xmlns="http://www.w3.org/2000/svg"></svg>
        <div id="dagNodes"></div>
      </div>
      <div class="dag-status">连线：拖右侧圆点到下游 / 左侧圆点到上游；点线后在下方设状态（蓝实线=无条件、绿实线=成功、红虚线=失败，灰淡=禁用）；Del/Backspace 删除选中线或节点，Esc 取消，工具栏「连线管理」可表单化改接。</div>
      <div class="dag-inspector"><div class="dag-inspector-head">节点配置面板 · FDL 式页签<span class="hint" id="dagInspectorHint">未选中节点</span></div><div id="dagProps"></div></div>
    </div>
  </div>
</div>

<div class="pane" id="dq">
  <div class="form">
    <label><b>任务 code</b><input id="q-task" type="text"></label>
    <label><b>字段</b><input id="q-field" type="text" placeholder="Product"></label>
    <label><b>规则类型</b><select id="q-type"><option>not_null</option><option>unique</option><option>min</option><option>max</option><option>regex</option><option>enum</option><option>range</option></select></label>
    <label><b>阈值</b><input id="q-threshold" type="text"></label>
    <label><b>级别</b><select id="q-sev"><option>warn</option><option>error</option></select></label>
    <label><b>步骤 ID</b><input id="q-step" type="text" placeholder="0=不限"></label>
    <label class="wide"><b>备注</b><input id="q-note" type="text" style="width:96%"></label>
  </div>
  <div class="row"><button class="btn" id="q-save">新增规则</button><span class="hint" id="q-msg"></span></div>
  <table><thead><tr><th>任务</th><th>字段</th><th>规则</th><th>阈值</th><th>级别</th><th>操作</th></tr></thead><tbody id="q-body"></tbody></table>
</div>

<div class="pane" id="runs">
  <div class="row"><label>任务 code（空=全部）<input id="r-task" type="text"></label><button class="btn" id="r-load">刷新</button></div>
  <table><thead><tr><th>run_id</th><th>任务</th><th>状态</th><th>入/出行</th><th>耗时ms</th><th>开始</th><th>错误</th></tr></thead><tbody id="r-body"></tbody></table>
  <h3 style="margin-top:16px">调度实例（B1）</h3>
  <div class="row"><button class="btn ghost" id="ins-load">刷新实例</button><span class="hint">cron 心跳：php shell/scheduler_tick.php</span></div>
  <table><thead><tr><th>instance_id</th><th>task_id</th><th>scheduled_at</th><th>trigger</th><th>状态</th><th>run_id</th><th>操作</th></tr></thead><tbody id="ins-body"></tbody></table>
  <h3 style="margin-top:16px">节点事件日志（F1-2 · 含发布版本水印）</h3>
  <div class="row">
    <label>任务 code<input id="ev-task" type="text" placeholder="填任务后查询"></label>
    <label>事件类型<select id="ev-type"><option value="">全部</option></select></label>
    <label>级别<select id="ev-level"><option value="">全部</option><option>info</option><option>warn</option><option>error</option></select></label>
    <label>run_id（可空）<input id="ev-run" type="text"></label>
    <button class="btn" id="ev-load">刷新事件</button>
  </div>
  <table><thead><tr><th>时间</th><th>run_id</th><th>seq</th><th>节点</th><th>事件类型</th><th>级别</th><th>版本</th><th>消息 / 明细</th></tr></thead><tbody id="ev-body"></tbody></table>
</div>

<script>
function $(id){return document.getElementById(id);}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
async function api(url,body){var o=body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{};return (await fetch(url,o)).json();}
document.querySelectorAll('.tab').forEach(function(t){t.onclick=function(){document.querySelectorAll('.tab').forEach(function(x){x.classList.remove('on');});document.querySelectorAll('.pane').forEach(function(x){x.classList.remove('on');});t.classList.add('on');$(t.dataset.p).classList.add('on');if(t.dataset.p==='designer'&&window.DAGDesigner){window.DAGDesigner.refresh();}}});
/* 🗺️ GF04 能力地图入口直达（2026-11-22）：?tab=<paneId> 激活指定页签；非法值回落默认页签，不报错 */
(function(){var q=new URLSearchParams(location.search).get('tab')||'';if(!/^(sources|tasks|designer|dq|runs)$/.test(q))return;var t=document.querySelector('.tab[data-p="'+q+'"]');if(t)t.click();})();
function st(s){var c=(s==='active'||s==='success'||s==='done')?'on':((s==='error'||s==='failed')?'off':'');return '<span class="tag '+c+'">'+esc(s)+'</span>';}

window.__sources=[];window.__types={};
var SAMPLES={restful:{"url":"https://host/api/items","data_path":"data","since_param":"updated_at"},odata:{"base_url":"https://host","service":"SERVICE_SRV","entity":"Entities","version":"v2","auth_profile":"AUTH"},pgsql:{"host":"127.0.0.1","port":5432,"database":"rawdata","table":"public.raw_api_record","since_column":"created_at","limit":1000},sqlite:{"path":"D:/wnmp/conf/fixture.sqlite","table":"items","limit":100},mssql:{"host":"127.0.0.1","port":1433,"database":"demo","table":"dbo.items"},mysql:{"host":"127.0.0.1","port":3306,"database":"demo","table":"items","user_key":"ZS_MYSQL_USER","pass_key":"ZS_MYSQL_PASS"},mongo:{"endpoint":"https://data.mongodb-api.com/app/<id>/endpoint/data/v1","database":"demo","collection":"items","api_key_ref":"ZS_MONGO_API_KEY"}};
async function loadTypes(){var j=await api('/api/fdl/source/types');if(!j.ok)return;window.__types=j.data||{};window.__aliases=j.aliases||{};var sel=$('s-type'),h='';Object.keys(window.__types).forEach(function(k){var t=window.__types[k];h+='<option value="'+esc(k)+'">'+esc(t.label)+(t.capability&&!t.capability.available?'（缺扩展，可先存配置）':'')+'</option>';});sel.innerHTML=h;syncDriver();}
function syncDriver(){var k=$('s-type').value,t=window.__types[k];if(t)$('s-driver').value=t.driver;var s=SAMPLES[k]||{};if(!$('s-config').value.trim())$('s-config').value=JSON.stringify(s,null,2);var tip=t&&t.capability?t.capability.reason:'';$('s-msg').textContent=tip;}
$('s-type').onchange=syncDriver;
async function loadSources(){var j=await api('/api/fdl/sources');window.__sources=j.data||[];var h='';window.__sources.forEach(function(s){h+='<tr><td>'+esc(s.code)+'</td><td>'+esc(s.name)+'</td><td>'+esc(s.type)+'</td><td>'+esc(s.driver)+'</td><td>'+st(s.status)+'</td><td>'+esc(s.last_test_at||'-')+'</td><td><button class="btn sm ghost" onclick="editSrc(\''+esc(s.code)+'\')">编辑</button> <button class="btn sm ghost" onclick="testSrc(\''+esc(s.code)+'\')">测试</button> <button class="btn sm danger" onclick="delSrc(\''+esc(s.code)+'\')">删</button></td></tr>';});$('s-body').innerHTML=h||'<tr><td colspan="7" class="hint">暂无数据源</td></tr>';}
window.editSrc=function(c){var s=(window.__sources||[]).find(function(x){return x.code===c;});if(!s)return;['code','name','ref','url','note'].forEach(function(k){$('s-'+k).value=s[k]||'';});
var canon=window.__aliases&&window.__aliases[(s.type||'').toLowerCase()];var tp=canon||s.type||'restful';$('s-type').value=tp;$('s-driver').value=s.driver||'';var parsed={};try{parsed=s.config_json?JSON.parse(s.config_json):{};}catch(e){parsed={};}$('s-config').value=Object.keys(parsed).length?JSON.stringify(parsed,null,2):'';if(!$('s-config').value.trim())$('s-config').value=JSON.stringify(SAMPLES[tp]||{},null,2);};
window.testSrc=async function(c){var j=await api('/api/fdl/source/test',{code:c});toast(j.ok?'测试通过':'测试失败: '+(j.error||''));loadSources();};
window.delSrc=async function(c){if(!confirm('删除数据源 '+c+'?'))return;var j=await api('/api/fdl/source/delete',{code:c});toast(j.ok?'已删':(j.error||'失败'));loadSources();};
$('s-save').onclick=async function(){var cfg;try{cfg=JSON.parse($('s-config').value||'{}');}catch(e){toast('类型配置 JSON 解析失败');return;}var d={code:$('s-code').value.trim(),name:$('s-name').value.trim(),type:$('s-type').value,driver:$('s-driver').value,config_json:cfg,config_ref:$('s-ref').value.trim(),base_url:$('s-url').value.trim(),note:$('s-note').value.trim()};if(!d.code){toast('code 必填');return;}var j=await api('/api/fdl/source/save',d);toast(j.ok?'已保存':(j.error||'失败'));if(j.ok)loadSources();};

async function loadTasks(){var j=await api('/api/fdl/tasks');var h='';(j.data||[]).forEach(function(t){h+='<tr><td>'+esc(t.code)+'</td><td>'+esc(t.name)+'</td><td>v'+esc(t.version)+'</td><td>'+st(t.status)+'</td><td>-</td><td><button class="btn sm ghost" onclick="viewTask(\''+esc(t.code)+'\')">详情</button> <button class="btn sm" onclick="toggleTask(\''+esc(t.code)+'\',\''+(t.status==='active'?'disabled':'active')+'\')">'+(t.status==='active'?'下线':'上线')+'</button> <button class="btn sm danger" onclick="delTask(\''+esc(t.code)+'\')">删</button></td></tr>';});$('t-body').innerHTML=h||'<tr><td colspan="6" class="hint">暂无任务</td></tr>';}
window.viewTask=async function(c){var j=await api('/api/fdl/task/'+encodeURIComponent(c));if(!j.ok){toast(j.error||'读取失败');return;}var d=j.data;$('t-code').value=d.task.code;$('t-name').value=d.task.name;$('t-sid').value=d.task.source_id;$('t-trigger').value=d.task.trigger_type;$('t-cron').value=d.task.cron||'';$('t-status').value=d.task.status;$('t-steps').value=JSON.stringify(d.steps.map(function(s){return {seq:s.seq,type:s.type,name:s.name,config:s.config,depends_on:s.depends_on,enabled:s.enabled};}),null,2);$('t-detail').innerHTML='<div class="hint">步骤 '+d.steps.length+' 个 · 质量规则 '+d.rules.length+' 条 · 已载入上方表单可编辑</div>';if(window.DAGDesigner){window.DAGDesigner.loadSteps(d.steps.map(function(s){return {seq:s.seq,type:s.type,name:s.name,config:s.config,depends_on:s.depends_on,enabled:s.enabled};}));}};
window.toggleTask=async function(c,s){var j=await api('/api/fdl/task/toggle',{code:c,status:s});toast(j.ok?'已切换':(j.error||'失败'));loadTasks();};
window.delTask=async function(c){if(!confirm('删除任务 '+c+'（含步骤/运行/断点/规则）?'))return;var j=await api('/api/fdl/task/delete',{code:c});toast(j.ok?'已删':(j.error||'失败'));loadTasks();};
$('t-save').onclick=async function(){var steps;try{steps=JSON.parse($('t-steps').value);}catch(e){toast('DAG JSON 解析失败');return;}var d={task:{code:$('t-code').value.trim(),name:$('t-name').value.trim(),source_id:+$('t-sid').value||0,trigger_type:$('t-trigger').value,cron:$('t-cron').value.trim(),status:$('t-status').value},steps:steps};var j=await api('/api/fdl/task/save',d);toast(j.ok?'已保存':(j.error||'失败'));if(j.ok)loadTasks();};
$('t-load-canvas').onclick=function(){document.querySelector('.tab[data-p="designer"]').click();if(window.DAGDesigner){window.DAGDesigner.loadFromTextarea();}};
async function setSched(on){var c=$('t-code').value.trim();if(!c){toast('先选任务');return;}var j=await api('/api/fdl/task/schedule',{code:c,enabled:on?1:0,cron:$('t-cron').value.trim()});toast(j.ok?(on?'调度已启用':'调度已停用'):(j.error||'失败'));}
$('t-sched-on').onclick=function(){setSched(true);};
$('t-sched-off').onclick=function(){setSched(false);};
$('t-run').onclick=async function(){var c=$('t-code').value.trim();if(!c){toast('先选任务');return;}this.textContent='⏳ 运行中…';var j=await api('/api/fdl/task/run',{code:c});this.textContent='立即运行';toast(j.ok?'运行完成':'运行失败: '+((j.data&&j.data.error)||j.error||''));loadRuns();};

async function loadDq(){var c=$('q-task').value.trim();if(!c){$('q-body').innerHTML='<tr><td colspan="6" class="hint">填任务 code 后查询</td></tr>';return;}var j=await api('/api/fdl/dq/'+encodeURIComponent(c));var h='';(j.data||[]).forEach(function(r){h+='<tr><td>'+esc(c)+'</td><td>'+esc(r.field)+'</td><td>'+esc(r.rule_type)+'</td><td>'+esc(r.threshold||'-')+'</td><td>'+esc(r.severity)+'</td><td><button class="btn sm danger" onclick="delDq('+r.id+')">删</button></td></tr>';});$('q-body').innerHTML=h||'<tr><td colspan="6" class="hint">暂无规则</td></tr>';}
window.delDq=async function(id){var j=await api('/api/fdl/dq/delete',{id:id});toast(j.ok?'已删':'失败');loadDq();};
$('q-task').onchange=loadDq;
$('q-save').onclick=async function(){var d={task_code:$('q-task').value.trim(),field:$('q-field').value.trim(),rule_type:$('q-type').value,threshold:$('q-threshold').value.trim(),severity:$('q-sev').value,step_id:+$('q-step').value||0,note:$('q-note').value.trim()};if(!d.task_code||!d.field){toast('任务 code 与字段必填');return;}var j=await api('/api/fdl/task/'+encodeURIComponent(d.task_code));if(!j.ok){toast('任务不存在');return;}d.task_id=j.data.task.id;delete d.task_code;var r=await api('/api/fdl/dq/save',d);toast(r.ok?'已新增':(r.error||'失败'));if(r.ok)loadDq();};

async function loadRuns(){var c=$('r-task').value.trim();var j=await api('/api/fdl/runs'+(c?'?task_code='+encodeURIComponent(c):''));var h='';(j.data||[]).forEach(function(r){h+='<tr><td><pre>'+esc(r.run_id)+'</pre></td><td>'+esc(r.task_version||'')+'</td><td>'+st(r.status)+'</td><td>'+esc(r.rows_in||0)+'/'+esc(r.rows_out||0)+'</td><td>'+esc(r.elapsed_ms||0)+'</td><td>'+esc(r.started_at||'')+'</td><td><pre>'+esc(r.error||'')+'</pre></td></tr>';});$('r-body').innerHTML=h||'<tr><td colspan="7" class="hint">暂无运行记录</td></tr>';}
$('r-load').onclick=loadRuns;
async function loadInstances(){var j=await api('/api/fdl/instances');var h='';(j.data||[]).forEach(function(x){h+='<tr><td><pre>'+esc(x.instance_id)+'</pre></td><td>'+esc(x.task_id)+'</td><td>'+esc(x.scheduled_at||'')+'</td><td>'+esc(x.trigger_type||'')+'</td><td>'+st(x.status)+'</td><td><pre>'+esc(x.run_id||'')+'</pre></td><td>'+(x.status==='running'||x.status==='pending'?'<button class="btn sm danger" onclick="killIns(\''+esc(x.instance_id)+'\')">终止</button>':'-')+'</td></tr>';});$('ins-body').innerHTML=h||'<tr><td colspan="7" class="hint">暂无调度实例</td></tr>';}
window.killIns=async function(id){var j=await api('/api/fdl/instance/kill',{instance_id:id});toast(j.ok?'已标记终止':'失败: '+(j.error||''));loadInstances();};
$('ins-load').onclick=loadInstances;
async function loadEvents(){var c=$('ev-task').value.trim();if(!c){$('ev-body').innerHTML='<tr><td colspan="8" class="hint">填任务 code 后查询</td></tr>';return;}var q='?task_code='+encodeURIComponent(c)+'&type='+encodeURIComponent($('ev-type').value)+'&level='+encodeURIComponent($('ev-level').value)+'&run_id='+encodeURIComponent($('ev-run').value.trim());var j=await api('/api/fdl/task/events'+q);if(!j.ok){toast(j.error||'事件读取失败');return;}if($('ev-type').options.length<3){$('ev-type').innerHTML='<option value="">全部</option>'+(j.types||[]).map(function(t){return '<option>'+esc(t)+'</option>';}).join('');}var h='';(j.rows||[]).forEach(function(e){var d=e.detail||{};var link=d.issue_id?' <button class="btn sm ghost" onclick="showIssue(\''+esc(c)+'\','+d.issue_id+')">问题详情</button>':'';h+='<tr><td>'+esc(e.created_at)+'</td><td><pre>'+esc(e.run_id)+'</pre></td><td>'+esc(e.step_seq)+'</td><td>'+esc(e.node_name)+'</td><td>'+esc(e.event_type)+'</td><td>'+esc(e.level)+'</td><td>V'+esc(e.publish_version)+'</td><td><pre>'+esc(e.message)+'</pre><pre class="hint">'+esc(JSON.stringify(d))+'</pre>'+link+'</td></tr>';});$('ev-body').innerHTML=h||'<tr><td colspan="8" class="hint">暂无事件</td></tr>';}
window.showIssue=async function(c,id){var j=await api('/api/fdl/dq/issues/'+encodeURIComponent(c));var it=(j.data||[]).find(function(x){return x.id===id;});toast(it?(it.field+' / '+it.rule_type+'：'+it.detail):('未找到问题 #'+id));};
$('ev-load').onclick=loadEvents;$('ev-task').onchange=loadEvents;$('ev-type').onchange=loadEvents;$('ev-level').onchange=loadEvents;
loadTypes();loadSources();loadTasks();loadRuns();loadInstances();
</script></body></html>
    <?php
    exit;
}
