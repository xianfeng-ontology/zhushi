<?php
/* GF06 定时数据开发台页面（仿 FDL doc-view-5 定时任务） */
if ($method === 'GET' && $path === '/timed-task-console') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    ?>
<!doctype html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<link rel="stylesheet" href="/assets/dag-designer.css?v=<?php echo (int) @filemtime(__DIR__ . '/../assets/dag-designer.css'); ?>">
<script src="/assets/dag-designer.js?v=<?php echo (int) @filemtime(__DIR__ . '/../assets/dag-designer.js'); ?>"></script>
<title>定时数据开发 · 铸实</title>
<style>
body{font-family:-apple-system,"Microsoft YaHei",sans-serif;margin:0;padding:18px 22px;background:#f5f7fa;color:#1f2733;font-size:14px}
h1{font-size:19px;margin:0 0 4px}.sub{color:#6b7280;font-size:12px;margin-bottom:12px}
.tag{display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px;background:#eef2ff;color:#3730a3}
.tag.on{background:#dcfce7;color:#166534}.tag.off{background:#fee2e2;color:#991b1b}.tag.draft{background:#fef3c7;color:#92400e}
.btn{border:1px solid #2563eb;background:#2563eb;color:#fff;padding:5px 12px;border-radius:5px;cursor:pointer;font-size:12px}
.btn.ghost{background:#fff;color:#2563eb}.btn.danger{background:#fff;color:#dc2626;border-color:#dc2626}
.btn.sm{padding:3px 8px;font-size:11px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:8px 0}
input,select,textarea{border:1px solid #cbd5e1;border-radius:5px;padding:6px 8px;font-size:13px;font-family:inherit}
label{font-size:12px;color:#4b5563}label b{display:block;margin-bottom:3px;color:#1f2733}
.hint{color:#9ca3af;font-size:12px}
.stats{display:flex;gap:10px;margin-bottom:12px}
.stat{background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:9px 16px;min-width:110px}
.stat b{display:block;font-size:20px;color:#2563eb}.stat span{font-size:11px;color:#6b7280}
.layout{display:flex;gap:12px;align-items:flex-start}
.side{width:220px;flex:none;background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:12px;min-height:420px}
.side-head{display:flex;justify-content:space-between;align-items:center;font-weight:600;font-size:13px;margin-bottom:10px}
.cat{display:flex;align-items:center;gap:6px;padding:7px 8px;border-radius:6px;cursor:pointer;font-size:13px;margin-bottom:3px}
.cat:hover{background:#f3f6fb}.cat.on{background:#eef2ff;color:#1d4ed8;font-weight:600}
.cat .n{margin-left:auto;color:#9ca3af;font-size:11px}
.cat .edit{margin-left:2px;color:#9ca3af;font-size:11px}
.main{flex:1;min-width:0;background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:14px}
table{border-collapse:collapse;width:100%;font-size:12px}th,td{border:1px solid #e3e8ef;padding:6px 8px;text-align:left}
th{background:#f3f6fb;font-weight:600}tr:hover td{background:#fafcff}
.meta-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;background:#f8fafc;border:1px solid #e3e8ef;border-radius:6px;padding:9px;margin-bottom:10px}
.mask{position:fixed;inset:0;background:rgba(15,23,42,.45);display:none;align-items:center;justify-content:center;z-index:99}
.mask.on{display:flex}.dlg{background:#fff;border-radius:9px;padding:18px;min-width:420px;max-width:760px;max-height:86vh;overflow:auto;box-shadow:0 12px 40px rgba(0,0,0,.18)}
.dlg h2{font-size:16px;margin:0 0 12px}.dlg .grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.mask-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
.node-group{margin-bottom:12px}.node-group h3{font-size:13px;margin:0 0 6px;color:#1d4ed8}
.node-item{font-size:12px;padding:4px 0;border-bottom:1px dashed #e3e8ef}.node-item b{color:#1f2733}
pre{margin:0;font-size:11px;white-space:pre-wrap;word-break:break-all;max-width:360px}
#runBox{margin-top:10px;max-height:180px;overflow:auto}
</style></head><body>
<h1>⏰ 定时数据开发 <span class="tag">GF06 · 仿 FDL 定时任务</span></h1>
<div class="sub">自定义流程分类 → 画布拖拽节点开发 → 草稿/发布双态 → Cron 调度与运行监控。执行底座复用 GF01，数据源复用 GF05。</div>
<div class="stats" id="stats"></div>

<div class="layout">
  <aside class="side">
    <div class="side-head"><span>流程分类</span><button class="btn sm ghost" id="catAdd">+ 新建</button></div>
    <div id="catList"></div>
    <div class="row" style="margin-top:12px"><button class="btn sm ghost" id="nodeHelp">📖 FDL 节点类型</button></div>
  </aside>
  <main class="main">
    <section id="viewList">
      <div class="row">
        <input type="text" id="flowQ" placeholder="搜索 code / 名称" style="min-width:220px">
        <button class="btn" id="flowAdd">+ 新建流程</button>
        <button class="btn ghost" id="flowRefresh">刷新</button>
        <span class="hint" id="flowMsg"></span>
      </div>
      <table><thead><tr><th>code</th><th>名称</th><th>分类</th><th>状态</th><th>节点</th><th>运行</th><th>操作</th></tr></thead><tbody id="flowBody"></tbody></table>
    </section>

    <section id="viewCanvas" style="display:none">
      <div class="meta-bar">
        <label><b>流程 code</b><input id="t-code" type="text" style="width:150px"></label>
        <label><b>名称</b><input id="t-name" type="text" style="width:150px"></label>
        <label><b>数据源 ID</b><input id="t-sid" type="text" style="width:70px" value="0"></label>
        <label><b>触发方式</b><select id="t-trigger"><option>manual</option><option>cron</option><option>event</option></select></label>
        <label><b>cron</b><input id="t-cron" type="text" style="width:110px" placeholder="0 2 * * *"></label>
        <label><b>状态</b><select id="t-status"><option>draft</option><option>active</option><option>disabled</option></select></label>
        <button class="btn sm ghost" id="backList">← 返回列表</button>
        <textarea id="t-steps" style="display:none">[]</textarea>
      </div>
      <div class="dag-wrap">
        <div class="dag-panel"><h3>节点面板</h3><div class="dag-palette" id="dagPalette"></div></div>
        <div class="dag-panel dag-canvas-panel">
          <div class="dag-toolbar">
            <button class="btn sm" id="dagLoad">载入已发布</button>
            <button class="btn sm" id="dagSave">保存草稿</button>
            <button class="btn sm ghost" id="dagLayout">自动布局</button>
            <button class="btn sm ghost" id="dagSample">示例流程</button>
            <button class="btn sm ghost" id="dagLinkMgr">连线管理</button>
            <button class="btn sm ghost" id="dagCancelLink">取消连线</button>
            <button class="btn sm ghost" id="dagParams">参数列表</button>
            <button class="btn sm ghost" id="dagVersions">版本</button>
            <button class="btn sm" id="dagPublish">发布</button>
            <button class="btn sm danger" id="dagClear">清空</button>
            <span class="hint" id="dagStatus">就绪</span>
          </div>
          <div class="dag-canvas" id="dagCanvas">
            <svg id="dagEdges" xmlns="http://www.w3.org/2000/svg"></svg>
            <div id="dagNodes"></div>
          </div>
          <div class="dag-status">连线：拖右侧圆点到下游 / 左侧圆点到上游；点线后在下方设状态（蓝实线=无条件、绿实线=成功、红虚线=失败，灰淡=禁用）；Del/Backspace 删除选中线或节点，Esc 取消。</div>
          <div class="dag-inspector"><div class="dag-inspector-head">节点配置 · FDL 式页签<span class="hint" id="dagInspectorHint">未选中节点</span></div><div id="dagProps"></div></div>
        </div>
      </div>
      <div class="row"><button class="btn ghost" id="btnRunFlow">▶ 立即运行</button><button class="btn ghost" id="btnSched">⏱ 调度设置</button><span class="hint" id="canvasMsg"></span></div>
      <div id="runBox"></div>
    </section>
  </main>
</div>

<div class="mask" id="catMask"><div class="dlg" style="min-width:400px">
  <h2 id="catTitle">新建流程分类</h2>
  <div class="grid">
    <label><b>code（大写字母开头）</b><input id="c-code" type="text" placeholder="ERP_BATCH"></label>
    <label><b>名称</b><input id="c-name" type="text" placeholder="ERP 批处理"></label>
    <label><b>图标</b><input id="c-icon" type="text" value="📁"></label>
    <label><b>颜色</b><input id="c-color" type="text" value="#2563eb"></label>
    <label><b>排序</b><input id="c-sort" type="text" value="50"></label>
    <label><b>说明</b><input id="c-desc" type="text"></label>
  </div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('catMask')">取消</button><button class="btn" id="catSave">保存</button></div>
</div></div>

<div class="mask" id="flowMask"><div class="dlg" style="min-width:400px">
  <h2>新建数据处理流程</h2>
  <div class="grid">
    <label><b>流程 code</b><input id="f-code" type="text" placeholder="JOB_MATERIAL_SYNC"></label>
    <label><b>名称</b><input id="f-name" type="text" placeholder="物料主数据同步"></label>
    <label><b>所属分类</b><select id="f-cat"></select></label>
    <label><b>触发方式</b><select id="f-trigger"><option>manual</option><option>cron</option></select></label>
    <label><b>cron（触发为 cron 时）</b><input id="f-cron" type="text" placeholder="0 2 * * *"></label>
  </div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('flowMask')">取消</button><button class="btn" id="flowSave">创建并开发</button></div>
</div></div>

<div class="mask" id="schedMask"><div class="dlg" style="min-width:400px">
  <h2>调度设置 · <span id="s-code"></span></h2>
  <div class="grid">
    <label><b>cron 表达式</b><input id="s-cron" type="text" placeholder="0 2 * * *"></label>
    <label><b>失败重试次数</b><input id="s-attempts" type="text" value="1"></label>
    <label><b>超时（秒）</b><input id="s-timeout" type="text" value="300"></label>
    <label><b>启用调度</b><select id="s-enabled"><option value="0">否</option><option value="1">是</option></select></label>
  </div>
  <div class="hint" style="margin-top:8px">调度由外部心跳驱动：<code>php shell/scheduler_tick.php</code>（系统 cron / zTasker 每分钟调用）。</div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('schedMask')">取消</button><button class="btn" id="schedSave">保存调度</button></div>
</div></div>

<div class="mask" id="nodeMask"><div class="dlg">
  <h2>FDL 定时任务 · 节点类型（doc-view-5 §2.2）</h2>
  <div id="nodeBody" class="hint">加载中…</div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('nodeMask')">关闭</button></div>
</div></div>

<script>
function $(id){return document.getElementById(id);}
function esc(s){return String(s==null?'':s).replace(/[&<>\"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
async function api(url,body){var o=body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{};return (await fetch(url,o)).json();}
function closeMask(id){$(id).classList.remove('on');}
function openMask(id){$(id).classList.add('on');}
function st(s){var c=(s==='active'||s==='published')?'on':((s==='error'||s==='failed')?'off':(s==='draft'?'draft':''));return '<span class="tag '+c+'">'+esc(s||'-')+'</span>';}

/* GF06 画布适配：只覆盖端点，默认契约保持 GF01 不变 */
window.DAGDesigner.configure({
  draftSaveUrl:'/api/timed-task/flow/draft/save',
  publishUrl:'/api/timed-task/flow/publish',
  extraPayload:function(){return {category_code:state.current};}
});

var state={categories:[],current:'__all__',flows:[],nodeTypes:null};

async function loadMeta(){
  var j=await api('/api/timed-task/meta'); if(!j.ok){toast(j.error||'元数据读取失败');return;}
  state.categories=j.data.categories||[];
  var s=j.data.stats||{};
  $('stats').innerHTML='<div class="stat"><b>'+esc(s.flows||0)+'</b><span>流程总数</span></div>'
    +'<div class="stat"><b>'+esc(s.active||0)+'</b><span>已上线</span></div>'
    +'<div class="stat"><b>'+esc(s.drafts||0)+'</b><span>待发布草稿</span></div>'
    +'<div class="stat"><b>'+esc(state.categories.length)+'</b><span>自定义分类</span></div>';
  renderCats();
  var opts='<option value="__all__">全部流程</option>';
  state.categories.forEach(function(c){opts+='<option value="'+esc(c.code)+'">'+esc(c.icon||'')+' '+esc(c.name)+'</option>';});
  $('f-cat').innerHTML=opts;
}
function renderCats(){
  var h='<div class="cat'+(state.current==='__all__'?' on':'')+'" onclick="pickCat(\'__all__\')">📂 全部流程 <span class="n">·</span></div>';
  state.categories.forEach(function(c){
    h+='<div class="cat'+(state.current===c.code?' on':'')+'" onclick="pickCat(\''+esc(c.code)+'\')">'
      +'<span>'+esc(c.icon||'📁')+'</span><span>'+esc(c.name)+'</span>'
      +'<span class="n">'+esc(c.flow_count||0)+'</span>'
      +'<span class="edit" onclick="event.stopPropagation();editCat(\''+esc(c.code)+'\')">✎</span></div>';
  });
  $('catList').innerHTML=h;
}
window.pickCat=function(c){state.current=c;renderCats();loadFlows();};
async function loadFlows(){
  var q=$('flowQ').value.trim();
  var j=await api('/api/timed-task/flows?category='+encodeURIComponent(state.current)+'&q='+encodeURIComponent(q));
  if(!j.ok){$('flowMsg').textContent=j.error||'读取失败';return;}
  state.flows=j.data||[];
  var h='';
  state.flows.forEach(function(f){
    var acts='<button class="btn sm" onclick="openFlow(\''+esc(f.code)+'\')">开发</button> '
      +'<button class="btn sm ghost" onclick="runFlow(\''+esc(f.code)+'\')">运行</button> '
      +'<button class="btn sm ghost" onclick="openSched(\''+esc(f.code)+'\',\''+esc(f.cron||'')+'\')">调度</button> '
      +'<button class="btn sm danger" onclick="delFlow(\''+esc(f.code)+'\')">删</button>';
    h+='<tr><td><b>'+esc(f.code)+'</b></td><td>'+esc(f.name)+'</td><td>'+esc(f.category_icon||'')+' '+esc(f.category_name||'未分类')+'</td>'
      +'<td>'+st(f.status)+(f.draft_status==='draft'?' '+st('draft'):'')+'</td>'
      +'<td>'+esc(f.step_count||0)+'</td><td>'+esc(f.run_count||0)+'</td><td>'+acts+'</td></tr>';
  });
  $('flowBody').innerHTML=h||'<tr><td colspan="7" class="hint">该分类下暂无流程，点「+ 新建流程」开始画布开发</td></tr>';
  $('flowMsg').textContent='共 '+state.flows.length+' 个流程';
}
function showView(v){$('viewList').style.display=v==='list'?'':'none';$('viewCanvas').style.display=v==='canvas'?'':'none';if(v==='canvas')window.DAGDesigner.refresh();}
async function openFlow(code){
  var j=await api('/api/timed-task/flow/'+encodeURIComponent(code));
  if(!j.ok){toast(j.error||'读取失败');return;}
  var d=j.data,t=d.task||{};
  $('t-code').value=t.code||'';$('t-name').value=t.name||'';$('t-sid').value=t.source_id||0;
  $('t-trigger').value=t.trigger_type||'manual';$('t-cron').value=t.cron||'';$('t-status').value=t.status||'draft';
  if(d.category_code)state.current=d.category_code;
  var steps=d.draft&&d.draft.steps&&d.draft.steps.length?d.draft.steps:(d.steps||[]);
  window.DAGDesigner.loadSteps(steps);
  $('canvasMsg').textContent=(d.draft&&d.draft.steps&&d.draft.steps.length?'已载入草稿 v'+d.draft.version:'已载入已发布版本')+' · '+steps.length+' 个节点';
  $('runBox').innerHTML='';showView('canvas');
}
window.openFlow=openFlow;
$('backList').onclick=function(){showView('list');loadFlows();loadMeta();};
$('flowRefresh').onclick=loadFlows;
$('flowQ').oninput=loadFlows;
$('flowAdd').onclick=function(){if(state.current==='__all__'){$('f-cat').value='CUSTOM';}else{$('f-cat').value=state.current;}openMask('flowMask');};
$('flowSave').onclick=async function(){
  var code=$('f-code').value.trim(),name=$('f-name').value.trim(),cat=$('f-cat').value;
  if(!code||!name){toast('code 与名称必填');return;}
  var j=await api('/api/timed-task/flow/save',{code:code,name:name,category_code:cat,steps:[],
    trigger_type:$('f-trigger').value,cron:$('f-cron').value.trim(),status:'draft'});
  if(!j.ok){toast(j.error||'创建失败');return;}
  closeMask('flowMask');toast('流程已创建');state.current=cat;renderCats();loadFlows();openFlow(code);
};
window.runFlow=async function(code){
  toast('运行中…');var j=await api('/api/timed-task/flow/run',{code:code});
  toast(j.ok?'运行完成':'运行失败：'+((j.data&&j.data.error)||j.error||''));
  $('runBox').innerHTML='<pre>'+esc(JSON.stringify(j.data||j,null,2))+'</pre>';loadFlows();
};
window.delFlow=async function(code){if(!confirm('删除流程 '+code+'（含步骤与运行记录）？'))return;var j=await api('/api/timed-task/flow/delete',{code:code});toast(j.ok?'已删除':(j.error||'失败'));loadFlows();loadMeta();};
window.openSched=function(code,cron){$('s-code').textContent=code;$('s-cron').value=cron||'';$('s-enabled').value='0';openMask('schedMask');};
$('schedSave').onclick=async function(){
  var j=await api('/api/timed-task/flow/schedule',{code:$('s-code').textContent,enabled:+$('s-enabled').value,
    cron:$('s-cron').value.trim(),max_attempts:+$('s-attempts').value||1,timeout_sec:+$('s-timeout').value||300});
  toast(j.ok?'调度已保存':(j.error||'失败'));if(j.ok)closeMask('schedMask');loadFlows();
};
$('btnRunFlow').onclick=function(){runFlow($('t-code').value.trim());};
$('btnSched').onclick=function(){openSched($('t-code').value.trim(),$('t-cron').value.trim());};

/* 分类管理 */
var editingCat='';
$('catAdd').onclick=function(){editingCat='';$('catTitle').textContent='新建流程分类';['code','name','icon','color','sort','desc'].forEach(function(k){$('c-'+k).value=({icon:'📁',color:'#2563eb',sort:50})[k]||'';});openMask('catMask');};
window.editCat=function(code){
  var c=(state.categories||[]).find(function(x){return x.code===code;});if(!c)return;
  editingCat=code;$('catTitle').textContent='编辑分类 · '+code;
  $('c-code').value=c.code;$('c-name').value=c.name;$('c-icon').value=c.icon||'📁';
  $('c-color').value=c.color||'#2563eb';$('c-sort').value=c.sort||0;$('c-desc').value=c.description||'';
  openMask('catMask');
};
$('catSave').onclick=async function(){
  var code=$('c-code').value.trim();
  var d={code:editingCat||code,name:$('c-name').value.trim(),icon:$('c-icon').value.trim(),color:$('c-color').value.trim(),sort:+$('c-sort').value||0,description:$('c-desc').value.trim()};
  if(!d.code||!d.name){toast('code 与名称必填');return;}
  var j=await api('/api/timed-task/category/save',d);
  toast(j.ok?'分类已保存':(j.error||'失败'));if(j.ok){closeMask('catMask');state.current=d.code;loadMeta();loadFlows();}
};

/* FDL 节点类型说明 */
$('nodeHelp').onclick=async function(){
  if(!state.nodeTypes){var j=await api('/api/timed-task/node-types');state.nodeTypes=j.data||{};}
  var h='';Object.keys(state.nodeTypes).forEach(function(g){
    h+='<div class="node-group"><h3>'+esc(g)+'</h3>'+state.nodeTypes[g].map(function(n){
      return '<div class="node-item"><b>'+esc(n.name)+'</b> <span class="hint">'+esc(n.type)+'</span> — '+esc(n.desc)+'</div>';
    }).join('')+'</div>';
  });
  $('nodeBody').innerHTML=h;openMask('nodeMask');
};

loadMeta();loadFlows();
</script></body></html>
    <?php
    exit;
}
