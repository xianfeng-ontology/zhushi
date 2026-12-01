<?php
/**
 * 铸实 · OData/REST 结构化表单专项判据（2026-11-23）
 * 用法：php conf/odata_form_verify.php
 * 静态核对：画布字段 ⊆ 连接器已支持键名；JSON 字段结构化落配；凭据不外显。
 */
$base = dirname(__DIR__);
$js = (string) file_get_contents($base . '/assets/dag-designer.js');
$rest = (string) file_get_contents($base . '/app/Connectors/RestApiConnector.php');
$odata = (string) file_get_contents($base . '/app/Connectors/OdataConnector.php');
$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}

/* F1 改动前备份存在 */
$backs = glob($base . '/assets/dag-designer.js.bak-before-odata-form-20261123-*') ?: [];
ck('F1', '画布改动前已备份', count($backs) >= 1, 'backups=' . count($backs));

/* F2 新页签存在且字段齐全 */
$tab = strpos($js, "{ tab: 'OData/REST 请求'") !== false;
$fields = ['url', 'method', 'version', 'auth_profile', 'auth_type', 'auth_user_key',
           'auth_pass_key', 'headers', 'query', 'page_param', 'max_pages', 'page_size',
           'data_path', 'since_field', 'limit'];
$missing = [];
foreach ($fields as $f) {
    if (strpos($js, "['" . $f . "',") === false) { $missing[] = $f; }
}
ck('F2', 'OData/REST 页签覆盖连接器字段', $tab && !$missing,
   'tab=' . (int) $tab . ' missing=' . implode(',', $missing));

/* F3 JSON 字段结构化解析（不是字符串透传） */
$jsonRender = strpos($js, "data-json=\"1\"") !== false;
$jsonParse = strpos($js, "JSON.parse(t.value)") !== false
          && strpos($js, "kind === 'json'") !== false;
ck('F3', 'JSON 字段渲染标记与实时解析', $jsonRender && $jsonParse,
   'render=' . (int) $jsonRender . ' parse=' . (int) $jsonParse);

/* F4 凭据边界：只暴露 secrets.ini 键名，不出现 Authorization 明文输入 */
$hasAuthKey = strpos($js, 'auth_user_key') !== false && strpos($js, 'auth_pass_key') !== false;
$hasHeaderHint = strpos($js, '禁止填明文凭据') !== false;
$plainAuth = (bool) preg_match('/\[\s*[\'"]authorization[\'"]\s*,/', $js);
ck('F4', '凭据只走键名引用且页面有禁止明文提示',
   $hasAuthKey && $hasHeaderHint && !$plainAuth,
   'keys=' . (int) $hasAuthKey . ' hint=' . (int) $hasHeaderHint . ' plain=' . (int) $plainAuth);

/* F5 画布字段与连接器真实支持能力对照 */
$need = ['headers', 'query', 'auth_type', 'page_param', 'max_pages', 'page_size', 'data_path'];
$noSupport = [];
foreach ($need as $f) {
    if (strpos($rest, "['" . $f . "']") === false && strpos($rest, "['" . $f . "']") === false) {
        $noSupport[] = $f;
    }
}
$odataProfile = strpos($odata, 'auth_profile') !== false;
ck('F5', '字段均有连接器实现承接', !$noSupport && $odataProfile,
   'unsupported=' . implode(',', $noSupport) . ' odata_profile=' . (int) $odataProfile);

$fail = array_values(array_filter($res, fn($r) => !$r['pass']));
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . ' ' . $r['name'] . "\n    raw: " . $r['raw'] . "\n";
}
echo 'RESULT ' . (count($res) - count($fail)) . '/' . count($res) . ' ' . ($fail ? 'FAILED' : 'ALL PASS') . "\n";
exit($fail ? 1 : 0);
