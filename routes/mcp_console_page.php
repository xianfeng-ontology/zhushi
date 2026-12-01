<?php
/* GF03 MCP 应用台页面 */
if ($method === 'GET' && $path === '/mcp-console') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    ?>
<!doctype html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<title>MCP 应用台 · 铸实</title>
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
.hint{color:#9ca3af;padding:12px;text-align:center}.tag{display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px}
.tag.on{background:#dcfce7;color:#166534}.tag.off{background:#fee2e2;color:#991b1b}
.warn{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;padding:9px 12px;border-radius:6px;font-size:12px;margin-bottom:12px}
.token{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;padding:10px;border-radius:6px;font-family:monospace;font-size:12px;word-break:break-all;margin:8px 0}
</style></head><body>
<h1>🤖 MCP 应用台 <span class="tag on">GF03 · AI Ready</span></h1>
<div class="sub">把治理后的 API 发布为受控 MCP Tool：token 鉴权 · Tool 白名单 · 可追溯 —— 对齐 FDL 5.0 MCP 应用</div>
<div class="warn">⚠ 总开关 <b>ZS_MCP_ENABLE=0</b>：本页只做配置，Agent 调用仍关闭；联调需老路单独拍板开启。token 明文<b>仅创建/轮换时显示一次</b>，请立即保存。</div>

<div class="card">
  <h3 style="margin:0 0 8px;font-size:14px">新建 / 编辑 MCP 应用</h3>
  <div class="form">
    <label><b>code</b><input id="m-code" placeholder="AGENT_SALES"></label>
    <label><b>name</b><input id="m-name" placeholder="销售 Agent"></label>
    <label><b>expires_at（空=长期）</b><input id="m-exp" placeholder="2027-01-01 00:00:00"></label>
    <label><b>status</b><select id="m-status"><option>active</option><option>disabled</option></select></label>
  </div>
  <div class="row"><b style="font-size:12px">开放 Tool（只列 active 接口）</b></div>
  <div id="m-apis" class="row"></div>
  <div class="row"><button class="btn" id="m-save">保存应用</button><button class="btn ghost" id="m-rotate">轮换 token</button><span class="hint" id="m-msg"></span></div>
  <div id="m-token" style="display:none"></div>
</div>

<div class="card">
  <h3 style="margin:0 0 8px;font-size:14px">已建 MCP 应用</h3>
  <table><thead><tr><th>code</th><th>name</th><th>开放 Tool</th><th>到期</th><th>状态</th><th>操作</th></tr></thead><tbody id="m-body"></tbody></table>
  <div class="row"><span class="hint">连接信息：<b>URL = https://&lt;host&gt;/mcp</b> · Header: <b>Authorization: Bearer &lt;token&gt;</b> · JSON 配置见下方</span></div>
  <pre id="m-json" style="background:#f8fafc;border:1px solid #e3e8ef;padding:10px;border-radius:6px;font-size:12px;overflow:auto">{}</pre>
</div>

<script>
function $(id){return document.getElementById(id);}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
async function api(url,body){var o=body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{};return (await fetch(url,o)).json();}
var apis=[];
async function init(){var j=await api('/api/mcp-console/apis');apis=j.data||[];var h='';apis.forEach(function(r){h+='<label style="border:1px solid #e3e8ef;padding:5px 9px;border-radius:5px"><input type="checkbox" class="m-api" value="'+esc(r.code)+'"> '+esc(r.code)+' <span class="hint">'+esc(r.path||'')+'</span></label>';});$('m-apis').innerHTML=h||'<span class="hint">暂无 active 接口，请先在 GF02 注册并启用</span>';load();}
function payload(){return {code:$('m-code').value.trim(),name:$('m-name').value.trim(),expires_at:$('m-exp').value.trim(),status:$('m-status').value,api_codes:Array.prototype.slice.call(document.querySelectorAll('.m-api:checked')).map(function(x){return x.value;})};}
async function save(){var d=payload();if(!d.code){toast('code 必填');return;}var j=await api('/api/mcp-console/save',d);showTok(j);toast(j.ok?'已保存':(j.error||'失败'));if(j.ok)load();}
async function rotate(){var d=payload();if(!d.code){toast('code 必填');return;}if(!confirm('轮换将立即使旧 token 失效，继续?'))return;var j=await api('/api/mcp-console/rotate',d);showTok(j);toast(j.ok?'已轮换':(j.error||'失败'));if(j.ok)load();}
function showTok(j){var box=$('m-token');if(j.token){box.style.display='block';box.innerHTML='<b>⚠ 请立即复制保存（仅此一次）</b><div class="token">'+esc(j.token)+'</div>';}else box.style.display='none';}
async function load(){var j=await api('/api/mcp-console/list');var h='';(j.data||[]).forEach(function(r){var c=[];try{c=JSON.parse(r.api_codes||'[]');}catch(e){}h+='<tr><td>'+esc(r.code)+'</td><td>'+esc(r.name)+'</td><td>'+esc(c.join(', ')||'—')+'</td><td>'+esc(r.expires_at||'长期')+'</td><td><span class="tag '+(r.status==='active'?'on':'off')+'">'+esc(r.status)+'</span></td><td><button class="btn sm ghost" onclick="editM(\''+esc(r.code)+'\')">编辑</button> <button class="btn sm danger" onclick="delM(\''+esc(r.code)+'\')">删</button></td></tr>';});$('m-body').innerHTML=h||'<tr><td colspan="6" class="hint">暂无 MCP 应用</td></tr>';}
window.editM=async function(c){var j=await api('/api/mcp-console/get?code='+encodeURIComponent(c));if(!j.ok){toast(j.error||'读取失败');return;}var d=j.data;$('m-code').value=d.code;$('m-name').value=d.name;$('m-exp').value=d.expires_at||'';$('m-status').value=d.status;var sel=[];try{sel=JSON.parse(d.api_codes||'[]');}catch(e){}document.querySelectorAll('.m-api').forEach(function(x){x.checked=sel.indexOf(x.value)>=0;});var first=(j.data||[]);config(c);};
window.delM=async function(c){if(!confirm('删除 MCP 应用 '+c+'?'))return;var j=await api('/api/mcp-console/delete',{code:c});toast(j.ok?'已删':(j.error||'失败'));load();};
function config(c){$('m-json').textContent=JSON.stringify({mcpServers:{zhushi:{type:'http',url:(location.origin||'https://host')+'/mcp',headers:{Authorization:'Bearer <在保存时用返回的 token 替换>'}}}},null,2);}
$('m-save').onclick=save;$('m-rotate').onclick=rotate;config();init();
</script></body></html>
    <?php
    exit;
}
