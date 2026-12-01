<?php
/**
 * GF05 数据源管理台页面：/datasource-console
 * FDL 对照见 docs/独立数据源APP-FDL对照与差异-20261123.md
 */
if ($method === 'GET' && $path === '/datasource-console') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    $isAdmin = (($me['role'] ?? '') === 'admin');
    ?>
<!doctype html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<title>数据源管理台 · 铸实</title>
<style>
body{font-family:-apple-system,"Microsoft YaHei",sans-serif;margin:0;padding:18px 22px;background:#f5f7fa;color:#1f2733;font-size:14px}
h1{font-size:19px;margin:0 0 4px}.sub{color:#6b7280;font-size:12px;margin-bottom:14px;line-height:1.7}
.card{background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:14px 16px;margin-bottom:12px}
.row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.between{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.btn{border:1px solid #2563eb;background:#2563eb;color:#fff;border-radius:6px;padding:7px 13px;cursor:pointer;font-size:12px}
.btn:hover{filter:brightness(.95)}.btn.sm{padding:4px 9px}.btn.ghost{background:#fff;color:#2563eb}
.btn.danger{background:#fff;color:#dc2626;border-color:#e5a4a4}.btn:disabled{opacity:.5;cursor:not-allowed}
input,select,textarea{border:1px solid #d7dde6;border-radius:6px;padding:6px 8px;font-size:12px;background:#fff;color:#1f2733;max-width:100%}
input[type=checkbox]{width:auto}label{display:flex;flex-direction:column;gap:3px;font-size:12px;color:#4b5563}
label b{color:#374151;font-weight:600}.hint{color:#6b7280;font-size:11px;line-height:1.6}
table{width:100%;border-collapse:collapse;font-size:12px}th,td{padding:7px 8px;border-bottom:1px solid #eef1f5;text-align:left;vertical-align:top}
th{color:#6b7280;font-weight:600;background:#f8fafc}.tag{display:inline-block;padding:2px 7px;border-radius:10px;font-size:11px;background:#eef2ff;color:#3730a3}
.tag.on{background:#dcfce7;color:#15803d}.tag.off{background:#fee2e2;color:#b91c1c}
.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}.tab{border:1px solid #d7dde6;background:#fff;border-radius:16px;padding:5px 12px;cursor:pointer;font-size:12px}
.tab.on{background:#1d4ed8;color:#fff;border-color:#1d4ed8}
.mask{position:fixed;inset:0;background:rgba(15,23,42,.4);display:none;align-items:center;justify-content:center;z-index:50;padding:16px}
.mask.on{display:flex}.dlg{background:#fff;border-radius:10px;width:min(720px,96vw);max-height:88vh;overflow:auto;padding:18px}
.dlg h2{font-size:16px;margin:0 0 12px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.grid .wide{grid-column:1/-1}.mask-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
pre{background:#0f172a;color:#e2e8f0;padding:10px;border-radius:6px;overflow:auto;font-size:11px;white-space:pre-wrap;word-break:break-all}
.empty{color:#9ca3af;padding:18px;text-align:center}
.q{display:inline-flex;align-items:center;justify-content:center;width:15px;height:15px;border-radius:50%;border:1px solid #93a2b8;color:#64748b;font-size:10px;cursor:help;flex:none;margin-left:3px}
.q:hover{background:#2563eb;color:#fff;border-color:#2563eb}
.hl{background:#fff7d6;outline:2px solid #f59e0b}
.kv{width:100%;font-size:12px}.kv td:nth-child(1){width:24%;font-weight:600;color:#374151}.kv td:nth-child(3){width:34%;color:#6b7280}
.notice{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;padding:8px 10px;border-radius:6px;font-size:12px;line-height:1.6}
</style></head><body>
<h1>🔗 数据源管理台 <span class="tag">GF05</span></h1>
<div class="sub">FDL「管理系统 &gt; 数据连接管理」的本地对应：先配置数据源，再在任务/其他 APP 中按 <code>code</code> 引用。凭据只填 secrets.ini 引用名，不填明文。</div>
<div class="card">
  <div class="tabs" id="tabs"></div>
  <div class="row" style="margin-bottom:10px">
    <input id="q" placeholder="搜索 code / 名称 / 类型" style="width:240px">
    <?php if ($isAdmin): ?><button class="btn" id="add">+ 新建数据源</button><?php endif; ?>
    <button class="btn ghost sm" id="reload">刷新</button>
    <span class="hint" id="stat"></span>
  </div>
  <table><thead><tr><th>code</th><th>名称</th><th>类型</th><th>驱动</th><th>状态/测试</th><th>引用</th><th>操作</th></tr></thead><tbody id="body"></tbody></table>
</div>

<div class="mask" id="editMask"><div class="dlg">
  <div class="between"><h2 id="editTitle">新建数据源</h2>
    <div class="row"><button class="btn ghost sm" id="f-import">↥ 导入 FDL 配置</button><button class="btn ghost sm" id="f-help">📖 配置帮助</button><button class="btn ghost sm" id="f-ai">✨ AI 帮我填</button></div>
  </div>
  <div class="hint" style="margin-bottom:8px">每项配置后的 <b>?</b> 可看字段说明与样例；「配置帮助」给出完整示例并支持一键填入；AI 建议只回填表单，保存与测试仍由你确认。</div>
  <div class="grid">
    <label><b>数据源类型<span class="q" data-tophelp="type">?</span></b><select id="f-type"></select></label>
    <label><b>code（唯一，供其他 APP 引用）<span class="q" data-tophelp="code">?</span></b><input id="f-code" placeholder="如 PG_ERP"></label>
    <label><b>名称<span class="q" data-tophelp="name">?</span></b><input id="f-name" placeholder="如 ERP PostgreSQL 主库"></label>
    <label><b>secrets 配置引用 config_ref<span class="q" data-tophelp="ref">?</span></b><input id="f-ref" placeholder="可选，如 erp_pg"></label>
    <label><b>base_url（旧字段兼容）<span class="q" data-tophelp="url">?</span></b><input id="f-url" placeholder="可选，如 https://api.example.com"></label>
    <label><b>备注<span class="q" data-tophelp="note">?</span></b><input id="f-note" placeholder="可选，一句话说明用途"></label>
    <div class="wide" id="f-rules"></div>
    <div class="wide hint" id="f-tip"></div>
  </div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('editMask')">取消</button><button class="btn" id="f-save">保存</button></div>
</div></div>

<div class="mask" id="helpMask"><div class="dlg">
  <div class="between"><h2 id="helpTitle">配置帮助</h2><button class="btn ghost sm" onclick="closeMask('helpMask')">关闭</button></div>
  <div id="helpBody"></div>
  <div class="mask-foot"><button class="btn ghost" id="helpCopy">复制示例 JSON</button><button class="btn" id="helpFill">一键填入表单</button></div>
</div></div>

<div class="mask" id="importMask"><div class="dlg">
  <div class="between"><h2>导入 FDL 配置（AI 映射）</h2><button class="btn ghost sm" onclick="closeMask('importMask')">关闭</button></div>
  <p class="hint">粘贴 FDL 的数据源配置片段。password/user/token 等敏感值会先在服务端脱敏再交给 AI，明文不会进入 prompt、配置库或日志。映射结果只回填表单，保存仍需人工确认。</p>
  <textarea id="impText" rows="7" style="width:100%" placeholder="host => 10.1.1.12&#10;用户名/口令等敏感字段请留空，在 secrets.ini 中配置&#10;dbName => prd&#10;charset => utf8"></textarea>
  <div class="row" style="margin:8px 0"><button class="btn" id="impRun">AI 映射</button><span class="hint">目标类型跟随当前编辑项：<b id="impType"></b></span></div>
  <div id="impResult"></div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('importMask')">取消</button><button class="btn" id="impFill" disabled>填入表单</button></div>
</div></div>

<div class="mask" id="aiMask"><div class="dlg">
  <div class="between"><h2>✨ AI 帮我填</h2><button class="btn ghost sm" onclick="closeMask('aiMask')">关闭</button></div>
  <p class="hint">用自然语言描述要连的系统，AI 会生成配置建议；<b>不会编造你没提供的地址/口令</b>，缺失项会列出来。生成后需人工核对并点「测试连接」。</p>
  <textarea id="aiDesc" rows="4" style="width:100%" placeholder="例如：连接内网 10.20.1.38:5432 的 erp_prod 库，只读 public.material 表，用户名口令在 secrets 里叫 ERP_PG_USER / ERP_PG_PASS"></textarea>
  <div class="row" style="margin:8px 0"><button class="btn" id="aiRun">生成配置建议</button><span class="hint" id="aiStatus"></span></div>
  <div id="aiResult"></div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('aiMask')">取消</button><button class="btn" id="aiFill" disabled>填入表单</button></div>
</div></div>

<div class="mask" id="viewMask"><div class="dlg">
  <h2 id="viewTitle">详情</h2><div id="viewBody"></div>
  <div class="mask-foot"><button class="btn ghost" onclick="closeMask('viewMask')">关闭</button></div>
</div></div>

<script>
var IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
function $(id){return document.getElementById(id);}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
async function api(url,body){var o=body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{};var r=await fetch(url,o);return r.json();}
function closeMask(id){$(id).classList.remove('on');}
var META={types:{},groups:{}}, SRC=[], FILTER='all';

async function loadMeta(){
  var j=await api('/api/datasource/meta'); if(!j.ok){toast(j.error||'元数据加载失败');return;}
  META=j; var h='<button class="tab'+(FILTER==='all'?' on':'')+'" data-g="all">全部</button>';
  Object.keys(j.groups||{}).forEach(function(k){h+='<button class="tab'+(FILTER===k?' on':'')+'" data-g="'+k+'">'+esc(j.groups[k].label)+'</button>';});
  $('tabs').innerHTML=h;
  $('tabs').querySelectorAll('.tab').forEach(function(b){b.onclick=function(){FILTER=b.dataset.g;loadMeta();render();};});
  var sel=$('f-type'), opt='';
  Object.keys(j.groups||{}).forEach(function(g){
    opt+='<optgroup label="'+esc(j.groups[g].label)+'">';
    (j.groups[g].types||[]).forEach(function(k){var t=j.types[k];if(t)opt+='<option value="'+k+'">'+esc(t.label)+'</option>';});
    opt+='</optgroup>';
  });
  sel.innerHTML=opt; if(!sel.value && Object.keys(j.types).length) sel.value=Object.keys(j.types)[0];
  syncRules();
}
async function loadSources(){
  var j=await api('/api/datasource/list'); if(!j.ok){toast(j.error||'列表加载失败');return;}
  SRC=j.data||[]; render();
}
function visibleRows(){
  var q=($('q').value||'').trim().toLowerCase();
  return SRC.filter(function(s){
    if(FILTER!=='all'){var g=META.groups[FILTER];if(!g||(g.types||[]).indexOf(s.type)<0)return false;}
    return !q || [s.code,s.name,s.type,s.driver].join(' ').toLowerCase().indexOf(q)>=0;
  });
}
function render(){
  var rows=visibleRows(), h='';
  rows.forEach(function(s){
    var t=META.types[s.type]||{};
    var cap=t.capability||{}; var tag='<span class="tag '+(s.status==='active'?'on':'off')+'">'+esc(s.status||'-')+'</span>';
    var test=s.last_test_at?('<div class="hint">'+esc(s.last_test_at)+'</div>'):'<div class="hint">未测试</div>';
    var ops='<button class="btn ghost sm" onclick="viewRefs(\''+esc(s.code)+'\')">引用</button> '
      +'<button class="btn ghost sm" onclick="viewUsage(\''+esc(s.code)+'\')">引用示例</button>';
    if(IS_ADMIN){
      ops+=' <button class="btn ghost sm" onclick="openEditor(\''+esc(s.code)+'\')">编辑</button>'
        +' <button class="btn ghost sm" onclick="testSrc(\''+esc(s.code)+'\')">测试</button>'
        +' <button class="btn ghost sm" onclick="copySrc(\''+esc(s.code)+'\')">复制</button>'
        +' <button class="btn danger sm" onclick="delSrc(\''+esc(s.code)+'\')">删</button>';
    }
    h+='<tr><td><b>'+esc(s.code)+'</b></td><td>'+esc(s.name)+'</td><td>'+esc(t.label||s.type)
      +'<div class="hint">'+esc(cap.reason||'')+'</div></td><td>'+esc(s.driver)+'</td><td>'+tag+test+'</td>'
      +'<td><button class="btn ghost sm" onclick="viewRefs(\''+esc(s.code)+'\')" id="rc-'+esc(s.code)+'">查看</button></td>'
      +'<td>'+ops+'</td></tr>';
  });
  $('body').innerHTML=h||'<tr><td colspan="7" class="empty">暂无数据源（或筛选无结果）</td></tr>';
  $('stat').textContent='共 '+SRC.length+' 个数据源，当前显示 '+rows.length+' 个';
  rows.forEach(function(s){
    api('/api/datasource/refs?code='+encodeURIComponent(s.code)).then(function(j){
      var el=$('rc-'+s.code); if(el&&j.ok) el.textContent=j.data.count+' 处引用';
    });
  });
}
function exText(v){
  if(v==null)return '';
  var s=typeof v==='string'?v:JSON.stringify(v);
  s=s.replace(/\n/g,'\\n');
  return s.length>70?s.slice(0,70)+'…':s;
}
function ruleInput(k,r,val){
  var t=r.type||'string', v=val==null?(r.default==null?'':r.default):val;
  var req=r.required?' *':'';
  var lab='<b>'+esc(k)+req+'<span class="q" data-help="'+esc(k)+'">?</span></b>';
  var ex=r.example!=null?r.example:null, exShort=ex==null?'':exText(ex);
  var tip='<span class="hint">'+esc(r.desc||'')+(exShort?' ｜ 例：'+esc(exShort):'')+'</span>';
  var ph=ex==null?'':exText(ex);
  if(t==='bool') return '<label class="wide" style="flex-direction:row;gap:6px"><input type="checkbox" data-rule="'+esc(k)+'" data-type="bool"'+(v?' checked':'')+'>'+lab+tip+'</label>';
  if(t==='enum') return '<label>'+lab+'<select data-rule="'+esc(k)+'" data-type="enum">'
    +(r.required?'<option value="">请选择</option>':'')
    +(r.options||[]).map(function(o){return '<option'+(String(v)===String(o)?' selected':'')+'>'+esc(o)+'</option>';}).join('')
    +'</select>'+tip+'</label>';
  if(t==='array'||t==='json'||t==='object') return '<label class="wide">'+lab+'<textarea data-rule="'+esc(k)+'" data-type="'+t+'" rows="3" style="width:100%" placeholder="'+esc(ph)+'">'
    +esc(typeof v==='string'?v:JSON.stringify(v==null?[]:v))+'</textarea>'+tip+'</label>';
  return '<label>'+lab+'<input data-rule="'+esc(k)+'" data-type="'+(t==='int'?'int':'string')+'" value="'+esc(v==null?'':v)+'" placeholder="'+esc(ph)+'">'+tip+'</label>';
}
function syncRules(){
  var k=$('f-type').value, t=META.types[k]||{}, rules=t.rules||{}, h='';
  Object.keys(rules).forEach(function(rk){h+=ruleInput(rk,rules[rk],null);});
  $('f-rules').innerHTML=h||'<span class="hint">该类型无额外配置项</span>';
  $('f-tip').textContent=(t.capability&&t.capability.reason?('本机能力：'+t.capability.reason):'')
    +' ｜ 禁止在配置中填写明文口令/token，只填 *_key / *_ref 引用名。';
}
$('f-type').onchange=syncRules;

/* GF05 帮助：顶层字段说明、单项帮助、完整示例 */
var TOP_HELP={
  type:{n:'数据源类型',d:'决定驱动、配置字段与执行连接器；切换后下方配置字段联动重绘。',e:'pgsql'},
  code:{n:'code',d:'全局唯一引用码，其他 APP/任务只存这个 code；建议大写下划线，保存后不可改。',e:'PG_ERP'},
  name:{n:'名称',d:'列表里显示的名字，便于识别用途。',e:'ERP PostgreSQL 主库'},
  ref:{n:'config_ref',d:'secrets.ini 的配置段/引用名；凭据只放这里，绝不写明文口令。',e:'erp_pg'},
  url:{n:'base_url',d:'旧版兼容字段；新类型请优先用规则里的 url / base_url 字段。',e:'https://api.example.com'},
  note:{n:'备注',d:'一句话说明用途、负责人或环境，便于团队识别。',e:'生产只读，供配方同步使用'}
};
var HELP_JSON='', AI_RESULT=null;
function showHelp(title,html,json){
  $('helpTitle').textContent=title;$('helpBody').innerHTML=html;HELP_JSON=json||'';
  $('helpFill').style.display=HELP_JSON?'':'none';$('helpCopy').style.display=HELP_JSON?'':'none';
  $('helpMask').classList.add('on');
}
function showTopHelp(k){
  var h=TOP_HELP[k]||{};
  showHelp('字段帮助 · '+(h.n||k),
    '<table class="kv"><tr><td>字段</td><td>'+esc(k)+'</td><td>顶层字段</td></tr>'
    +'<tr><td>说明</td><td colspan="2">'+esc(h.d||'')+'</td></tr>'
    +'<tr><td>样例</td><td colspan="2"><pre>'+esc(h.e||'（无）')+'</pre></td></tr></table>','');
}
function showFieldHelp(k){
  var t=$('f-type').value,m=META.types[t]||{},r=(m.rules||{})[k]||{};
  var ex=(m.examples&&m.examples[k]!=null)?m.examples[k]:(r.example!=null?r.example:null);
  var exFull=ex==null?'（该字段无样例，请按说明填写）':(typeof ex==='string'?ex:JSON.stringify(ex,null,2));
  showHelp('字段帮助 · '+k,'<table class="kv">'
    +'<tr><td>所属类型</td><td>'+esc(m.label||t)+'</td><td>'+esc(t)+'</td></tr>'
    +'<tr><td>字段</td><td>'+esc(k)+(r.required?' <b style="color:#dc2626">*必填</b>':'')+'</td><td>类型：'+esc(r.type||'string')+'</td></tr>'
    +'<tr><td>说明</td><td colspan="2">'+esc(r.desc||'')+'</td></tr>'
    +'<tr><td>默认值</td><td colspan="2"><pre>'+esc(r.default==null?'（空）':JSON.stringify(r.default))+'</pre></td></tr>'
    +'<tr><td>样例</td><td colspan="2"><pre>'+esc(exFull)+'</pre>'
    +'<button class="btn ghost sm" data-fill-one="'+esc(k)+'">只填这个字段</button></td></tr></table>','');
}
function showTypeHelp(){
  var t=$('f-type').value,m=META.types[t]||{},rules=m.rules||{},hp=m.help||{};
  var rows=Object.keys(rules).map(function(k){var r=rules[k];
    return '<tr><td>'+esc(k)+(r.required?' *':'')+'</td><td>'+esc(r.desc||'')+'</td><td>'+esc(exText(r.example!=null?r.example:r.default))+'</td></tr>';}).join('');
  var cfg=m.example_config||{};
  showHelp('配置帮助 · '+(m.label||t),
    '<p class="hint">'+esc(hp['帮助']||'')+'</p>'
    +'<p class="hint">本机能力：'+esc((m.capability||{}).reason||'')+'</p>'
    +'<table class="kv"><thead><tr><th>字段</th><th>含义</th><th>样例</th></tr></thead><tbody>'+rows+'</tbody></table>'
    +'<p class="hint" style="margin-top:10px">完整配置示例（可复制作为 config_json，或一键填入表单）：</p>'
    +'<pre>'+esc(JSON.stringify(cfg,null,2))+'</pre>'
    +'<div class="notice">安全边界：口令/token 一律不写明文，只填 secrets.ini 中的 *_key / *_ref 引用名；保存后请用「测试」验证连通性。</div>',
    JSON.stringify(cfg,null,2));
}
function applyConfig(cfg,top){
  cfg=cfg||{};
  Object.keys(cfg).forEach(function(k){
    var el=$('f-rules').querySelector('[data-rule="'+k+'"]');if(!el)return;
    var v=cfg[k];
    if(el.dataset.type==='bool')el.checked=!!v;
    else if(el.dataset.type==='int')el.value=v==null?'':(Number(v)||0);
    else if(el.dataset.type==='array'||el.dataset.type==='json'||el.dataset.type==='object')
      el.value=typeof v==='string'?v:JSON.stringify(v==null?(el.dataset.type==='object'?{}:[]):v,null,2);
    else el.value=v==null?'':v;
  });
  top=top||{};
  if(top.code)$('f-code').value=top.code;
  if(top.name)$('f-name').value=top.name;
  if(top.note)$('f-note').value=top.note;
}
function copyText(s){
  if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(s).then(function(){toast('已复制');},function(){fallbackCopy(s);});}
  else fallbackCopy(s);
}
function fallbackCopy(s){
  var ta=document.createElement('textarea');ta.value=s;document.body.appendChild(ta);ta.select();
  try{document.execCommand('copy');toast('已复制');}catch(e){toast('复制失败，请手动选择');}
  document.body.removeChild(ta);
}
$('editMask').addEventListener('click',function(e){
  var q=e.target.closest('[data-help],[data-tophelp]');if(!q)return;
  if(q.dataset.help)showFieldHelp(q.dataset.help);else showTopHelp(q.dataset.tophelp);
});
$('helpBody').addEventListener('click',function(e){
  var b=e.target.closest('[data-fill-one]');if(!b)return;
  var k=b.dataset.fillOne,m=META.types[$('f-type').value]||{};
  var ex=(m.examples&&m.examples[k]!=null)?m.examples[k]:null;
  if(ex==null){toast('该字段无样例');return;}
  var one={};one[k]=ex;applyConfig(one,{});closeMask('helpMask');toast('已填入 '+k+' 的样例');
});
$('f-help').onclick=showTypeHelp;
$('helpFill').onclick=function(){
  var m=META.types[$('f-type').value]||{},hp=m.help||{};
  applyConfig(m.example_config||{},{code:hp.code,name:hp.name});
  closeMask('helpMask');toast('示例已填入表单，请按需修改');
};
$('helpCopy').onclick=function(){copyText(HELP_JSON);};

/* GF05：FDL 配置导入——服务端脱敏后 AI 映射，只回填表单 */
var IMP_RESULT=null;
$('f-import').onclick=function(){
  $('impType').textContent=$('f-type').value;
  $('impResult').innerHTML='';$('impFill').disabled=true;IMP_RESULT=null;
  $('importMask').classList.add('on');
};
$('impRun').onclick=async function(){
  var txt=$('impText').value.trim();if(!txt){toast('请粘贴 FDL 配置');return;}
  $('impRun').disabled=true;$('impResult').innerHTML='<p class="hint">正在映射…</p>';
  var j;try{j=await api('/api/datasource/map-config',{type:$('f-type').value,text:txt});}
  catch(e){j={ok:false,error:'网络错误: '+e.message};}
  $('impRun').disabled=false;
  if(!j.ok){$('impResult').innerHTML='<div class="notice">'+esc(j.error||'映射失败')+'</div>';return;}
  IMP_RESULT=j.data;var d=IMP_RESULT;
  var un=(d.unmapped||[]).length
    ?'<p class="hint" style="color:#b45309">未映射字段：'+esc((d.unmapped||[]).join('、'))+'（本地无对应项，未编造）</p>':'';
  $('impResult').innerHTML='<p class="hint">'+esc(d.explanation||'')+'</p>'+un
    +'<p class="hint">已脱敏：'+esc((d.redacted||[]).join('、')||'无')+'；凭据引用名按本地 secrets 约定填入。</p>'
    +(d.valid?'':'<div class="notice">保存前还需补齐：'+esc(d.validation_error||'')
      +'（FDL 数据源只含连接信息，本地还需指定要读的表或 SQL）</div>')
    +'<pre>'+esc(JSON.stringify(d.config,null,2))+'</pre>'
    +'<p class="hint">'+esc(d.warning||'')+'</p>';
  $('impFill').disabled=false;
};
$('impFill').onclick=function(){
  if(!IMP_RESULT)return;
  applyConfig(IMP_RESULT.config,{});closeMask('importMask');
  toast('映射已填入表单，请核对并补齐后保存');
};

/* GF05：AI 建议——只回填表单，不自动保存/测试 */
$('f-ai').onclick=function(){
  var t=$('f-type').value,h=(META.types[t]||{}).help||{};
  if(!$('aiDesc').value.trim())$('aiDesc').value=h.desc||'';
  $('aiResult').innerHTML='';$('aiStatus').textContent='';$('aiFill').disabled=true;AI_RESULT=null;
  $('aiMask').classList.add('on');
};
$('aiRun').onclick=async function(){
  var d=$('aiDesc').value.trim();if(!d){toast('请描述数据源');return;}
  $('aiRun').disabled=true;$('aiStatus').textContent='AI 正在生成建议…';
  var j;try{j=await api('/api/datasource/ai-suggest',{type:$('f-type').value,description:d});}
  catch(e){j={ok:false,error:'网络错误: '+e.message};}
  $('aiRun').disabled=false;$('aiStatus').textContent='';
  if(!j.ok){$('aiResult').innerHTML='<div class="notice">'+esc(j.error||'生成失败')+'</div>';toast('生成失败');return;}
  AI_RESULT=j.data;var x=AI_RESULT;
  var miss=(x.missing||[]).length
    ?'<p class="hint" style="color:#b45309">未从描述中识别到：'+esc((x.missing||[]).join('、'))+'（已留空，请手工补齐）</p>'
    :'<p class="hint">必填项识别完整。</p>';
  $('aiResult').innerHTML='<p class="hint">'+esc(x.explanation||'')+'</p>'+miss
    +(x.valid?'':'<div class="notice">校验提示：'+esc(x.validation_error||'')+'</div>')
    +'<pre>'+esc(JSON.stringify({code:x.code,name:x.name,note:x.note,config:x.config},null,2))+'</pre>'
    +'<p class="hint">'+esc(x.warning||'')+'</p>';
  $('aiFill').disabled=false;
};
$('aiFill').onclick=function(){
  if(!AI_RESULT)return;
  applyConfig(AI_RESULT.config,{code:AI_RESULT.code,name:AI_RESULT.name,note:AI_RESULT.note});
  closeMask('aiMask');toast('建议已填入表单，请核对后保存并测试连接');
};
function openEditor(code){
  var s=code?SRC.find(function(x){return x.code===code;}):null;
  $('editTitle').textContent=s?('编辑数据源 · '+code):'新建数据源';
  $('f-code').value=s?s.code:''; $('f-code').disabled=!!s;
  $('f-name').value=s?s.name:''; $('f-ref').value=s?(s.config_ref||''):'';
  $('f-url').value=s?(s.base_url||''):''; $('f-note').value=s?(s.note||''):'';
  $('f-type').value=s?(META.types[s.type]?s.type:'restful'):($('f-type').value||'pgsql');
  syncRules();
  if(s&&s.config){Object.keys(s.config).forEach(function(k){var el=$('f-rules').querySelector('[data-rule="'+k+'"]');if(!el)return;
    var v=s.config[k]; if(el.dataset.type==='bool')el.checked=!!v;
    else if(el.dataset.type==='array'||el.dataset.type==='json'||el.dataset.type==='object')el.value=typeof v==='string'?v:JSON.stringify(v);
    else el.value=v==null?'':v;});}
  $('editMask').classList.add('on');
}
if($('add'))$('add').onclick=function(){openEditor(null);};
$('reload').onclick=function(){loadSources();};
$('q').oninput=render;
$('f-save').onclick=async function(){
  var k=$('f-type').value, rules=META.types[k].rules||{}, cfg={};
  $('f-rules').querySelectorAll('[data-rule]').forEach(function(el){
    var key=el.dataset.rule, t=el.dataset.type, v=el.value;
    if(t==='bool')v=el.checked; else if(t==='int')v=Number(v)||0;
    else if(t==='array'||t==='json'||t==='object'){
      var empty=(t==='object')?'{}':'[]';
      try{v=JSON.parse(v||empty);}catch(e){throw new Error(key+' 须为合法 JSON');}
    }
    cfg[key]=v;
  });
  var d={code:$('f-code').value.trim(),name:$('f-name').value.trim(),type:k,
    driver:(META.types[k]||{}).driver||k,config_json:cfg,config_ref:$('f-ref').value.trim(),
    base_url:$('f-url').value.trim(),note:$('f-note').value.trim()};
  if(!d.code){toast('code 必填');return;}
  var j=await api('/api/datasource/save',d);
  toast(j.ok?'已保存':(j.error||'失败')); if(j.ok){closeMask('editMask');loadSources();}
};
async function testSrc(code){var j=await api('/api/datasource/test',{code:code});toast(j.ok?'测试通过':'测试失败: '+(j.error||''));loadSources();}
async function copySrc(code){var j=await api('/api/datasource/copy',{code:code});toast(j.ok?('已复制为 '+j.data.code):(j.error||'失败'));loadSources();}
async function delSrc(code){var j=await api('/api/datasource/refs?code='+encodeURIComponent(code));
  if(j.ok&&j.data.count>0){toast('被 '+j.data.count+' 处引用，不能删除');return;}
  if(!confirm('删除数据源 '+code+'？'))return;
  var d=await api('/api/datasource/delete',{code:code});toast(d.ok?'已删除':(d.error||'失败'));loadSources();}
function openView(title,html){$('viewTitle').textContent=title;$('viewBody').innerHTML=html;$('viewMask').classList.add('on');}
async function viewRefs(code){var j=await api('/api/datasource/refs?code='+encodeURIComponent(code));if(!j.ok){toast(j.error||'读取失败');return;}
  var d=j.data, rows=(d.refs||[]).map(function(r){return '<tr><td>'+esc(r.task_code)+'</td><td>'+esc(r.task_name)+'</td><td>'+esc(r.seq)+' · '+esc(r.node)+'</td><td>'+esc(r.type)+'</td></tr>';}).join('');
  openView('引用关系 · '+code,'<p class="hint">共 '+d.count+' 处任务步骤引用（不维护独立引用表，实时扫描任务步骤配置）。</p><table><thead><tr><th>任务 code</th><th>任务名</th><th>节点</th><th>类型</th></tr></thead><tbody>'+(rows||'<tr><td colspan="4" class="empty">暂无引用</td></tr>')+'</tbody></table>');}
async function viewUsage(code){var j=await api('/api/datasource/resolve?code='+encodeURIComponent(code));if(!j.ok){toast(j.error||'读取失败');return;}
  var d=j.data;
  openView('跨 APP 引用示例 · '+code,
    '<p class="hint">其他 APP 只保存 code，不复制配置；运行时由仓储按 code 解析驱动与密钥引用。</p>'
    +'<pre>'+esc(JSON.stringify({task_config:{source:{connection:d.code}},resolve_api:'/api/datasource/resolve?code='+d.code},null,2))+'</pre>'
    +'<p class="hint">只读解析结果（已脱敏，凭据仅保留引用名）：</p><pre>'+esc(JSON.stringify(d,null,2))+'</pre>');}
loadMeta();loadSources();
</script></body></html>
    <?php
    exit;
}
