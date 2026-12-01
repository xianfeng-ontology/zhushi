<?php
/* GF02 接口服务台页面（类 PhalApi 配置化发布） */
if ($method === 'GET' && $path === '/api-console') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    ?>
<!doctype html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<title>接口服务台 · 铸实</title>
<style>
body{font-family:-apple-system,"Microsoft YaHei",sans-serif;margin:0;padding:18px 22px;background:#f5f7fa;color:#1f2733;font-size:14px}
h1{font-size:19px;margin:0 0 4px}.sub{color:#6b7280;font-size:12px;margin-bottom:14px}
.card{background:#fff;border:1px solid #e3e8ef;border-radius:8px;padding:16px;margin-bottom:14px}
table{border-collapse:collapse;width:100%;font-size:13px}th,td{border:1px solid #e3e8ef;padding:7px 9px;text-align:left}
th{background:#f3f6fb;font-weight:600}tr:hover td{background:#fafcff}
.btn{border:1px solid #2563eb;background:#2563eb;color:#fff;padding:5px 12px;border-radius:5px;cursor:pointer;font-size:12px}
.btn.ghost{background:#fff;color:#2563eb}.btn.danger{background:#fff;color:#dc2626;border-color:#dc2626}.btn.sm{padding:3px 8px;font-size:11px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:8px 0}
input,select{border:1px solid #cbd5e1;border-radius:5px;padding:6px 8px;font-size:13px;font-family:inherit}
label{font-size:12px;color:#4b5563}label b{display:block;margin-bottom:3px;color:#1f2733}
.form{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.tag{display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px}
.tag.on{background:#dcfce7;color:#166534}.tag.off{background:#fee2e2;color:#991b1b}.tag.draft{background:#fef3c7;color:#92400e}
.hint{color:#9ca3af;padding:12px;text-align:center}
.warn{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;padding:9px 12px;border-radius:6px;font-size:12px;margin-bottom:12px}
</style></head><body>
<h1>🔌 接口服务台 <span class="tag on">GF02 · 类 PhalApi</span></h1>
<div class="sub">接口注册 CRUD · 配置化发布 · 状态流转 —— 复用 ApiRegistry/ApiContract，统一 {ret,data,msg} 信封</div>
<div class="warn">⚠️ 总开关 <b>ZS_API_ENABLE=0</b>：本页只做接口配置，对外调用仍关闭；联调需老路单独拍板开启。</div>

<div class="card">
  <h3 style="margin:0 0 8px;font-size:14px">新增 / 编辑接口</h3>
  <div class="form">
    <label><b>code</b><input id="a-code" type="text" placeholder="PRODUCT_LIST"></label>
    <label><b>path</b><input id="a-path" type="text" placeholder="/api/v1/Product/list"></label>
    <label><b>method</b><select id="a-method"><option>GET</option><option>POST</option></select></label>
    <label><b>module</b><input id="a-module" type="text" placeholder="product"></label>
    <label><b>service_class</b><input id="a-svc" type="text" placeholder="App\Api\DemoApi"></label>
    <label><b>action</b><input id="a-action" type="text" placeholder="echoText"></label>
    <label><b>status</b><select id="a-status"><option>draft</option><option>active</option><option>disabled</option></select></label>
    <label><b>auth_required</b><select id="a-auth"><option value="1">是</option><option value="0">否</option></select></label>
    <label><b>rate_limit</b><input id="a-rate" type="text" value="60"></label>
    <label><b>version</b><input id="a-ver" type="text" value="1.0.0"></label>
  </div>
  <div class="row"><button class="btn" id="a-save">保存接口</button><span class="hint" id="a-msg"></span>
    <a href="/api/docs" target="_blank" class="btn ghost" style="text-decoration:none">在线文档/测试台 ↗</a></div>
</div>

<div class="card">
  <h3 style="margin:0 0 8px;font-size:14px">已注册接口</h3>
  <table><thead><tr><th>code</th><th>path</th><th>method</th><th>service_class</th><th>状态</th><th>版本</th><th>操作</th></tr></thead><tbody id="a-body"></tbody></table>
</div>

<div class="card">
  <h3 style="margin:0 0 8px;font-size:14px">调用应用（绑定后才能调用）</h3>
  <div class="form">
    <label><b>code</b><input id="p-code" placeholder="SALES_APP"></label>
    <label><b>name</b><input id="p-name" placeholder="销售系统"></label>
    <label><b>secret（仅此一次录入）</b><input id="p-secret" type="password" placeholder="写入 secrets.ini [api_apps]"></label>
    <label><b>rate_limit/分钟</b><input id="p-rate" value="60"></label>
    <label><b>ip_allow（空=不限）</b><input id="p-allow" placeholder="127.0.0.1,10.2.16.60"></label>
    <label><b>ip_deny</b><input id="p-deny"></label>
    <label><b>expires_at（空=长期）</b><input id="p-exp" placeholder="2027-01-01 00:00:00"></label>
  </div>
  <div class="row"><button class="btn" id="p-save">保存应用</button><span class="hint" id="p-msg"></span></div>
  <table><thead><tr><th>code</th><th>name</th><th>secret_ref</th><th>rate</th><th>ip_allow</th><th>到期</th><th>状态</th><th>操作</th></tr></thead><tbody id="p-body"></tbody></table>
</div>

<div class="card">
  <h3 style="margin:0 0 8px;font-size:14px">应用-接口绑定 <span class="hint">（选中应用后勾选可调用的接口；一旦某接口有绑定记录，未绑定的应用将被拒绝）</span></h3>
  <div class="row"><label><b>选择应用</b><select id="g-app" onchange="loadGrants()"></select></label></div>
  <div id="g-list" class="row"></div>
</div>

<script>
function $(id){return document.getElementById(id);}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
async function api(url,body){var o=body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{};return (await fetch(url,o)).json();}
function st(s){var c=s==='active'?'on':(s==='disabled'?'off':'draft');return '<span class="tag '+c+'">'+esc(s)+'</span>';}
async function load(){var j=await api('/api/api-console/list');var h='';(j.data||[]).forEach(function(r){h+='<tr><td>'+esc(r.code)+'</td><td>'+esc(r.path)+'</td><td>'+esc(r.method)+'</td><td>'+esc(r.service_class)+'</td><td>'+st(r.status)+'</td><td>'+esc(r.version||'')+'</td><td><button class="btn sm ghost" onclick="edit(\''+esc(r.code)+'\')">编辑</button> <button class="btn sm" onclick="setSt(\''+esc(r.code)+'\',\''+(r.status==='active'?'disabled':'active')+'\')">'+(r.status==='active'?'停用':'启用')+'</button> <button class="btn sm danger" onclick="del(\''+esc(r.code)+'\')">删</button></td></tr>';});$('a-body').innerHTML=h||'<tr><td colspan="7" class="hint">暂无注册接口（可新增，或看 Demo/Config 内置服务）</td></tr>';}
window.edit=async function(c){var j=await api('/api/api-console/get?code='+encodeURIComponent(c));if(!j.ok){toast(j.error||'读取失败');return;}var d=j.data;$('a-code').value=d.code;$('a-path').value=d.path;$('a-method').value=d.method;$('a-module').value=d.module||'';$('a-svc').value=d.service_class||'';$('a-action').value=d.action||'';$('a-status').value=d.status;$('a-auth').value=String(d.auth_required||0);$('a-rate').value=d.rate_limit||60;$('a-ver').value=d.version||'1.0.0';};
window.setSt=async function(c,s){var j=await api('/api/api-console/status',{code:c,status:s});toast(j.ok?'已切换':(j.error||'失败'));load();};
window.del=async function(c){if(!confirm('删除接口 '+c+'?'))return;var j=await api('/api/api-console/delete',{code:c});toast(j.ok?'已删':(j.error||'失败'));load();};
$('a-save').onclick=async function(){var d={code:$('a-code').value.trim(),path:$('a-path').value.trim(),method:$('a-method').value,module:$('a-module').value.trim(),service_class:$('a-svc').value.trim(),action:$('a-action').value.trim(),status:$('a-status').value,auth_required:+$('a-auth').value,rate_limit:+$('a-rate').value||60,version:$('a-ver').value.trim()||'1.0.0'};if(!d.code||!d.path){toast('code 与 path 必填');return;}var j=await api('/api/api-console/save',d);toast(j.ok?'已保存':(j.error||'失败'));if(j.ok)load();};

async function loadApps(){var j=await api('/api/api-console/apps');var rows=j.data||[],h='',opts='';rows.forEach(function(r){h+='<tr><td>'+esc(r.code)+'</td><td>'+esc(r.name)+'</td><td>'+esc(r.secret_ref)+'</td><td>'+esc(r.rate_limit)+'</td><td>'+esc(r.ip_allow||'—')+'</td><td>'+esc(r.expires_at||'长期')+'</td><td>'+st(r.status)+'</td><td><button class="btn sm danger" onclick="delApp(\''+esc(r.code)+'\')">删</button></td></tr>';opts+='<option value="'+esc(r.code)+'">'+esc(r.code)+' · '+esc(r.name)+'</option>';});$('p-body').innerHTML=h||'<tr><td colspan="8" class="hint">暂无应用</td></tr>';$('g-app').innerHTML=opts;loadGrants();}
$('p-save').onclick=async function(){var d={code:$('p-code').value.trim(),name:$('p-name').value.trim(),secret:$('p-secret').value,rate_limit:+$('p-rate').value||60,ip_allow:$('p-allow').value.trim(),ip_deny:$('p-deny').value.trim(),expires_at:$('p-exp').value.trim()};if(!d.code){toast('code 必填');return;}var j=await api('/api/api-console/app-save',d);toast(j.ok?'应用已保存（密钥已外置）':(j.error||'失败'));if(j.ok){$('p-secret').value='';loadApps();}};
window.delApp=async function(c){if(!confirm('删除应用 '+c+'?'))return;var j=await api('/api/api-console/app-delete',{code:c});toast(j.ok?'已删':(j.error||'失败'));loadApps();};
async function loadGrants(){var a=$('g-app').value;if(!a){$('g-list').innerHTML='<span class="hint">先建应用</span>';return;}var [gj,ij]=await Promise.all([api('/api/api-console/grants?app='+encodeURIComponent(a)),api('/api/api-console/list')]);var on={};(gj.data||[]).forEach(function(r){on[r.api_code]=r.enabled;});var h='';(ij.data||[]).forEach(function(r){var c=!!on[r.code];h+='<label style="border:1px solid #e3e8ef;padding:5px 9px;border-radius:5px"><input type="checkbox" '+(c?'checked':'')+' onchange="setGrant(\''+esc(a)+'\',\''+esc(r.code)+'\',this.checked)"> '+esc(r.code)+'</label>';});$('g-list').innerHTML=h||'<span class="hint">暂无接口</span>';}
window.setGrant=async function(a,c,on){var j=await api('/api/api-console/grant-set',{app:a,api:c,enabled:on?1:0});toast(j.ok?'已更新':(j.error||'失败'));};
load();loadApps();
</script></body></html>
    <?php
    exit;
}
