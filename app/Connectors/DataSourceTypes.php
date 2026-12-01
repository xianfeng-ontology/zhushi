<?php
/**
 * 铸实 · 数据源类型注册表（7 类，配置驱动；一处注册，界面/API/执行器共用）
 * 依据：docs/数据源类型注册与连接测试-开发文档-20261122.md §3
 *
 * 铁律：type=用户语义；driver=执行器键。别名只在这里归一，禁止各页面自行 if。
 */
namespace App\Connectors;

final class DataSourceTypes
{
    public const TYPES = [
        'restful' => [
            'label' => 'RESTful API', 'driver' => 'restful',
            'rules' => [
                'url' => ['type' => 'string', 'required' => true, 'desc' => 'REST 端点（host 须在出域白名单；支持 ${参数}）'],
                'method' => ['type' => 'enum', 'options' => ['GET', 'POST', 'PUT', 'DELETE'], 'default' => 'GET', 'desc' => 'HTTP 方法'],
                'headers' => ['type' => 'object', 'default' => [], 'desc' => '请求头 JSON 对象（值支持 ${参数}）'],
                'query' => ['type' => 'object', 'default' => [], 'desc' => 'Query 参数 JSON 对象（值支持 ${参数}）'],
                'body' => ['type' => 'string', 'default' => '', 'desc' => '请求体文本（支持 ${参数}；JSON 自动补 Content-Type）'],
                'tls' => ['type' => 'object', 'default' => [], 'desc' => 'TLS 选项 JSON（verify=false 仅自签内网，默认严格校验）'],
                'data_path' => ['type' => 'string', 'default' => 'data', 'desc' => '结果集 JSON 路径（点分隔）'],
                'auth_type' => ['type' => 'enum', 'options' => ['none', 'basic', 'hmac'], 'default' => 'none', 'desc' => '鉴权方式'],
                'auth_user_key' => ['type' => 'string', 'default' => '', 'desc' => 'secrets 用户名键名（非明文）'],
                'auth_pass_key' => ['type' => 'string', 'default' => '', 'desc' => 'secrets 口令键名（非明文）'],
                'page_param' => ['type' => 'string', 'default' => '', 'desc' => '分页参数名'],
                'since_param' => ['type' => 'string', 'default' => '', 'desc' => '增量时间参数名'],
                'since_format' => ['type' => 'string', 'default' => 'Y-m-d\TH:i:s', 'desc' => '增量时间格式'],
            ],
        ],
        'odata' => [
            'label' => 'OData', 'driver' => 'odata',
            'rules' => [
                'base_url' => ['type' => 'string', 'required' => true, 'desc' => '服务根 URL（或由 secrets [odata] 提供）'],
                'service' => ['type' => 'string', 'required' => true, 'desc' => 'OData 服务名'],
                'entity' => ['type' => 'string', 'required' => true, 'desc' => '实体集'],
                'version' => ['type' => 'enum', 'options' => ['v2', 'v4'], 'default' => 'v2', 'desc' => '协议版本'],
                'since_field' => ['type' => 'string', 'default' => 'LastChangeDate', 'desc' => '增量字段'],
                'auth_profile' => ['type' => 'string', 'default' => 'AUTH', 'desc' => 'secrets 凭据组名'],
            ],
        ],
        'pgsql' => [
            'label' => 'PostgreSQL', 'driver' => 'pgsql',
            'rules' => null, 'default_port' => '5432',
        ],
        'sqlite' => [
            'label' => 'SQLite', 'driver' => 'sqlite',
            'rules' => [
                'path' => ['type' => 'string', 'required' => true, 'desc' => '本地 .sqlite/.db 绝对路径（只读打开）'],
                'table' => ['type' => 'string', 'default' => '', 'desc' => '源表（与 sql 二选一）'],
                'sql' => ['type' => 'string', 'default' => '', 'desc' => '只读 SELECT/WITH'],
                'columns' => ['type' => 'array', 'default' => [], 'desc' => '列白名单'],
                'since_column' => ['type' => 'string', 'default' => '', 'desc' => '增量列'],
                'limit' => ['type' => 'int', 'default' => 10000, 'desc' => '最大拉取行数'],
            ],
        ],
        'mssql' => [
            'label' => 'SQL Server', 'driver' => 'mssql',
            'rules' => null, 'default_port' => '1433',
        ],
        'mysql' => [
            'label' => 'MySQL', 'driver' => 'mysql',
            'rules' => null, 'default_port' => '3306',
        ],
        'mongo' => [
            'label' => 'MongoDB', 'driver' => 'mongo',
            'rules' => [
                'endpoint' => ['type' => 'string', 'required' => true, 'desc' => 'Atlas Data API endpoint（host 须白名单）'],
                'database' => ['type' => 'string', 'required' => true, 'desc' => '库名'],
                'collection' => ['type' => 'string', 'required' => true, 'desc' => '集合名'],
                'data_source' => ['type' => 'string', 'default' => '', 'desc' => 'Atlas DataSource 名'],
                'api_key_ref' => ['type' => 'string', 'default' => 'ZS_MONGO_API_KEY', 'desc' => 'secrets [mongo] 中的键名（非明文）'],
                'since_field' => ['type' => 'string', 'default' => '', 'desc' => '增量字段'],
                'limit' => ['type' => 'int', 'default' => 1000, 'desc' => '最大拉取行数'],
            ],
        ],
        // GF05：服务器数据集（只读，对齐 FDL 数据集输入；本地真实支持 CSV/TXT/XML/内置）
        'dataset' => [
            'label' => '服务器数据集', 'driver' => 'dataset',
            'rules' => [
                'datasetType' => ['type' => 'enum', 'required' => true,
                    'options' => ['Excel', 'TXT', 'XML', 'CSV', '树数据集', '存储过程', '程序数据集', '内置数据集', '关联数据集'],
                    'desc' => '数据集类型（本地支持 CSV/TXT/XML/内置数据集）'],
                'dataset' => ['type' => 'string', 'default' => '', 'desc' => '数据集名称（展示/引用用）'],
                'path' => ['type' => 'string', 'default' => '', 'desc' => '文件路径（须在 allowRoot 内）'],
                'allowRoot' => ['type' => 'string', 'default' => 'D:/wnmp/data/etl', 'desc' => '允许根目录（防越界）'],
                'delimiter' => ['type' => 'string', 'default' => ',', 'desc' => '分隔符（TXT 可填 \\t）'],
                'encoding' => ['type' => 'enum', 'options' => ['UTF-8', 'GBK'], 'default' => 'UTF-8', 'desc' => '源文件编码'],
                'hasHeader' => ['type' => 'bool', 'default' => true, 'desc' => '首行是否为表头'],
                'inlineContent' => ['type' => 'string', 'default' => '', 'desc' => '内嵌 CSV/TXT 文本（优先于文件）'],
                'xmlContent' => ['type' => 'string', 'default' => '', 'desc' => '内嵌 XML（优先于文件）'],
                'rowXPath' => ['type' => 'string', 'default' => '*', 'desc' => 'XML 行节点点分路径（* = 根下所有节点）'],
                'datasetRows' => ['type' => 'array', 'default' => [], 'desc' => '内置数据集行（JSON 数组）'],
                'limit' => ['type' => 'int', 'default' => 10000, 'desc' => '最大拉取行数'],
            ],
        ],
    ];

    public const ALIASES = [
        'mango' => 'mongo', 'mongodb' => 'mongo',
        'postgresql' => 'pgsql', 'postgres' => 'pgsql',
        'sqlserver' => 'mssql', 'sqlsrv' => 'mssql', 'mssql_server' => 'mssql',
        'rest' => 'restful', 'rest_api' => 'restful', 'api' => 'restful',
        'sap_odata' => 'odata', 'odata_v2' => 'odata', 'odata_v4' => 'odata',
        'sqlite3' => 'sqlite', 'mariadb' => 'mysql',
        '数据集' => 'dataset', '服务器数据集' => 'dataset', 'server_dataset' => 'dataset',
    ];

    /** GF05 帮助：DB 类字段样例（集中定义，meta API 随 rules 下发） */
    private const DB_EXAMPLES = [
        'host' => '10.20.1.38', 'port' => 5432, 'database' => 'erp_prod',
        'table' => 'public.material', 'sql' => 'select material_code, name from public.material limit 100',
        'columns' => ['material_code', 'name'], 'since_column' => 'updated_at', 'limit' => 10000,
        'user_key' => 'ZS_PG_USER', 'pass_key' => 'ZS_PG_PASS',
    ];

    /** GF05 帮助：各类型字段样例，键名必须与 rules 一致 */
    private const TYPE_EXAMPLES = [
        'pgsql' => self::DB_EXAMPLES,
        'mssql' => ['port' => 1433, 'database' => 'ERPDB', 'table' => 'dbo.Material',
                    'sql' => 'select MaterialCode, Name from dbo.Material',
                    'user_key' => 'ZS_MSSQL_USER', 'pass_key' => 'ZS_MSSQL_PASS'],
        'mysql' => ['port' => 3306, 'database' => 'erp', 'table' => 'material',
                    'sql' => 'select code, name from material limit 100',
                    'user_key' => 'ZS_MYSQL_USER', 'pass_key' => 'ZS_MYSQL_PASS'],
        'restful' => [
            'url' => 'https://api.example.com/v1/materials', 'method' => 'GET',
            'headers' => ['Accept' => 'application/json', 'X-App-Id' => 'erp'],
            'query' => ['page' => '1', 'lang' => 'ZH'],
            'body' => '{"materialCode":"${product}","lang":"ZH"}',
            'tls' => ['verify' => true],
            'data_path' => 'data.items', 'auth_type' => 'none',
            'auth_user_key' => 'ZS_API_USER', 'auth_pass_key' => 'ZS_API_PASS',
            'page_param' => 'page', 'since_param' => 'updated_after',
            'since_format' => 'Y-m-d\TH:i:s',
        ],
        'odata' => [
            'base_url' => 'https://odata.example.com/sap/opu/odata', 'service' => 'MATERIAL_SRV',
            'entity' => 'MaterialSet', 'version' => 'v2', 'since_field' => 'LastChangeDate',
            'auth_profile' => 'AUTH',
        ],
        'sqlite' => [
            'path' => 'D:/wnmp/data/etl/ims_001.db', 'table' => 'materials',
            'sql' => 'select code, name from materials limit 100',
            'columns' => ['code', 'name'], 'since_column' => 'updated_at', 'limit' => 10000,
        ],
        'mongo' => [
            'endpoint' => 'https://data.mongodb-api.com/app/data-abcd/endpoint/data/v1/action/find',
            'database' => 'erp', 'collection' => 'material', 'data_source' => 'Cluster0',
            'api_key_ref' => 'ZS_MONGO_API_KEY', 'since_field' => 'updated_at', 'limit' => 1000,
        ],
        'dataset' => [
            'datasetType' => 'CSV', 'dataset' => '物料清单',
            'path' => 'D:/wnmp/data/etl/material.csv', 'allowRoot' => 'D:/wnmp/data/etl',
            'delimiter' => ',', 'encoding' => 'UTF-8', 'hasHeader' => true,
            'inlineContent' => "material_code,name\nM001,氯化钠",
            'xmlContent' => '<rows><row><k>1</k><name>示例</name></row></rows>',
            'rowXPath' => 'rows.row', 'datasetRows' => [['k' => 1, 'name' => '示例']], 'limit' => 10000,
        ],
    ];

    /** GF05 帮助：类型级说明 + AI 面板自然语言示例 */
    private const TYPE_HELP = [
        'pgsql' => ['帮助' => 'PostgreSQL 走 pdo_pgsql 直连；table 与 sql 二选一，仅允许只读 SELECT/WITH。口令不填明文，user_key/pass_key 填 secrets.ini [pgsql] 中的键名。',
                    'code' => 'PG_ERP', 'name' => 'ERP PostgreSQL 主库',
                    'desc' => '连接内网 10.20.1.38:5432 的 erp_prod 库，只读 public.material 表；用户名口令在 secrets 里叫 ZS_PG_USER 和 ZS_PG_PASS'],
        'mssql' => ['帮助' => 'SQL Server 优先 sqlsrv，失败自动回退系统 ODBC 驱动；端口默认 1433，table 与 sql 二选一，凭据只填引用名。',
                    'code' => 'MSSQL_ERP', 'name' => 'ERP SQL Server',
                    'desc' => '连接 SQL Server 服务器 10.20.1.39 的 ERPDB 库，读 dbo.Material，凭据引用名 ZS_MSSQL_USER / ZS_MSSQL_PASS'],
        'mysql' => ['帮助' => 'MySQL 走 pdo_mysql（或 mysqli 兼容路径）；端口默认 3306，table 与 sql 二选一，凭据只填引用名。',
                    'code' => 'MYSQL_ERP', 'name' => 'ERP MySQL',
                    'desc' => '连接 10.20.1.40:3306 的 erp 库，读 material 表，凭据引用名 ZS_MYSQL_USER / ZS_MYSQL_PASS'],
        'sqlite' => ['帮助' => 'SQLite 仅作本地/内部 Demo（与 FDL 官方限制一致）：填绝对路径，只读打开；table 与 sql 二选一，路径须在允许范围。',
                    'code' => 'SQLITE_LOCAL', 'name' => '本地 SQLite 配方库',
                    'desc' => '用本地 D:/wnmp/data/etl/ims_001.db 的 materials 表做数据源，取 code 和 name 两列'],
        'mongo' => ['帮助' => 'MongoDB 走 Atlas Data API（非原生驱动），endpoint 的 host 须在出域白名单；api_key_ref 填 secrets [mongo] 键名，禁止明文 key。',
                    'code' => 'MONGO_ATLAS', 'name' => 'MongoDB Atlas 物料集合',
                    'desc' => '用 Atlas Data API 读 erp 库的 material 集合，API key 引用名 ZS_MONGO_API_KEY'],
        'restful' => ['帮助' => 'RESTful API：url 必须完整且 host 在出域白名单；headers/query/body 的值可直接写 ${参数}，运行期按任务参数/循环项解析（未定义则原样保留）。鉴权凭据只填 auth_user_key/auth_pass_key 引用名，不写明文；TLS 默认严格校验，verify=false 仅限自签内网。',
                    'code' => 'REST_MATERIAL', 'name' => '物料 REST 接口',
                    'desc' => '从 https://api.example.com/v1/materials 分页取数，请求头 X-App-Id=erp，Query 带 lang=ZH，结果在 data.items；POST 时请求体用 {"materialCode":"${product}"}'],
        'odata' => ['帮助' => 'OData：base_url 为服务根，service/entity 拼出请求；v2/v4 按服务端协议选；auth_profile 是 secrets 凭据组名。',
                    'code' => 'ODATA_SAP', 'name' => 'SAP OData 物料服务',
                    'desc' => 'SAP OData v2，根地址 https://odata.example.com/sap/opu/odata，服务 MATERIAL_SRV，实体 MaterialSet，凭据组 AUTH'],
        'dataset' => ['帮助' => '服务器数据集：本地真实支持 CSV/TXT/XML/内置数据集；path 须在 allowRoot 内，或直接用 inlineContent/xmlContent/datasetRows。Excel/树/存储过程/程序/关联数据集暂不支持，会明确报错。',
                    'code' => 'DS_MATERIAL_CSV', 'name' => '物料 CSV 数据集',
                    'desc' => '内置 CSV 两列 material_code,name，内容为 M001,氯化钠，首行是表头；不要读文件'],
    ];

    /** DB 类通用字段规则 */
    private static function dbRules(string $port): array
    {
        return [
            'host' => ['type' => 'string', 'required' => true, 'desc' => '主机（可由 secrets 提供）'],
            'port' => ['type' => 'int', 'default' => (int) $port, 'desc' => '端口'],
            'database' => ['type' => 'string', 'required' => true, 'desc' => '库名'],
            'table' => ['type' => 'string', 'default' => '', 'desc' => '源表（与 sql 二选一）'],
            'sql' => ['type' => 'string', 'default' => '', 'desc' => '只读 SELECT/WITH'],
            'columns' => ['type' => 'array', 'default' => [], 'desc' => '列白名单'],
            'since_column' => ['type' => 'string', 'default' => '', 'desc' => '增量列'],
            'limit' => ['type' => 'int', 'default' => 10000, 'desc' => '最大拉取行数'],
            'user_key' => ['type' => 'string', 'default' => '', 'desc' => 'secrets 用户名键名（非明文）'],
            'pass_key' => ['type' => 'string', 'default' => '', 'desc' => 'secrets 口令键名（非明文）'],
        ];
    }

    public static function normalize(string $type): ?string
    {
        $t = strtolower(trim($type));
        if ($t === '') { return null; }
        if (isset(self::ALIASES[$t])) { return self::ALIASES[$t]; }
        return isset(self::TYPES[$t]) ? $t : null;
    }

    public static function driver(string $type): ?string
    {
        $t = self::normalize($type);
        return $t === null ? null : self::TYPES[$t]['driver'];
    }

    public static function rules(string $type): array
    {
        $t = self::normalize($type);
        if ($t === null) { return []; }
        $rules = self::TYPES[$t]['rules'] ?? null;
        if ($rules === null) {
            $rules = self::dbRules((string) (self::TYPES[$t]['default_port'] ?? '3306'));
        }
        return $rules;
    }

    /** 本机能力状态：不隐藏缺失，便于页面提示 */
    public static function capability(string $type): array
    {
        $t = self::normalize($type) ?? '';
        return match ($t) {
            'restful', 'odata' => ['available' => true, 'reason' => 'HTTP/HTTPS（cURL 白名单）'],
            'pgsql' => self::pdoCapability('pgsql', 'PostgreSQL'),
            'sqlite' => self::pdoCapability('sqlite', 'SQLite'),
            'mysql' => in_array('mysql', \PDO::getAvailableDrivers(), true)
                ? ['available' => true, 'reason' => 'MySQL（pdo_mysql，2026-11-22 启用）']
                : (function_exists('mysqli_connect')
                    ? ['available' => true, 'reason' => 'mysqli 兼容路径']
                    : ['available' => false, 'reason' => '缺少 mysqli 与 pdo_mysql 扩展']),
            'mssql' => in_array('odbc', \PDO::getAvailableDrivers(), true)
                ? ['available' => true, 'reason' => 'sqlsrv 优先，失败自动回退系统自带 SQL Server ODBC 驱动（2026-11-22 实测连通）']
                : (in_array('sqlsrv', \PDO::getAvailableDrivers(), true)
                    ? ['available' => true, 'reason' => 'PHP sqlsrv 5.14；真实连接需 ODBC Driver 17/18']
                    : ['available' => false, 'reason' => '缺少 pdo_sqlsrv 扩展（也无 pdo_odbc/odbc）']),
            'mongo' => extension_loaded('mongodb')
                ? ['available' => true, 'reason' => 'mongodb 扩展']
                : ['available' => true, 'reason' => 'MongoDB Atlas Data API（需 endpoint + api_key_ref；无本地扩展路径）'],
            'dataset' => ['available' => true, 'reason' => '服务器数据集（CSV/TXT/XML/内置数据集，只读；其余类型 fail loud）'],
            default => ['available' => false, 'reason' => '未知类型'],
        };
    }

    private static function pdoCapability(string $driver, string $label, array $fallback = []): array
    {
        $have = \PDO::getAvailableDrivers();
        if (in_array($driver, $have, true)) { return ['available' => true, 'reason' => $label . '（' . $driver . '）']; }
        foreach ($fallback as $f) {
            if (in_array($f, $have, true)) { return ['available' => true, 'reason' => $label . '（' . $f . '）']; }
        }
        return ['available' => false, 'reason' => '缺少 ' . $driver . ' 扩展' . ($fallback ? '（也无 ' . implode('/', $fallback) . '）' : '')];
    }

    /** 字段样例：与 rules 同键，未定义则返回空（不编造） */
    public static function examples(string $type): array
    {
        $t = self::normalize($type) ?? '';
        $ex = self::TYPE_EXAMPLES[$t] ?? [];
        if (array_key_exists('rules', self::TYPES[$t]) && self::TYPES[$t]['rules'] === null) {
            $ex = array_merge(self::DB_EXAMPLES, $ex);   // DB 类复用通用样例
        }
        return $ex;
    }

    /** 完整可复制的配置样例：优先 example，其次 default */
    public static function exampleConfig(string $type): array
    {
        $ex = self::examples($type);
        $out = [];
        foreach (self::rules($type) as $k => $r) {
            $out[$k] = array_key_exists($k, $ex) ? $ex[$k] : ($r['default'] ?? '');
        }
        return $out;
    }

    /** 类型级帮助与 AI 输入示例 */
    public static function help(string $type): array
    {
        $t = self::normalize($type) ?? '';
        return self::TYPE_HELP[$t] ?? ['帮助' => '', 'code' => '', 'name' => '', 'desc' => ''];
    }

    /**
     * AI 建议清洗：只保留注册表内字段并做类型转换，未知键/明文凭据键一律丢弃。
     * 注意：只做结构清洗，业务必填校验仍由 validateConfig() 负责。
     */
    public static function sanitizeConfig(string $type, array $raw): array
    {
        $out = [];
        foreach (self::rules($type) as $k => $r) {
            if (!array_key_exists($k, $raw)) { continue; }
            $v = $raw[$k];
            switch ($r['type'] ?? 'string') {
                case 'bool':
                    $v = is_string($v)
                        ? in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true)
                        : (bool) $v;
                    break;
                case 'int':
                    $v = is_numeric($v) ? (int) $v : (int) ($r['default'] ?? 0);
                    break;
                case 'array':
                case 'json':
                    if (is_string($v)) { $v = json_decode($v, true); }
                    $v = is_array($v) ? $v : [];
                    break;
                default:
                    $v = is_scalar($v) ? (string) $v : '';
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /** 注册表全量（供 UI/API） */
    public static function all(): array
    {
        $out = [];
        foreach (self::TYPES as $key => $v) {
            $rules = self::rules($key);
            $ex = self::examples($key);
            foreach ($rules as $rk => &$rule) {
                if (array_key_exists($rk, $ex)) { $rule['example'] = $ex[$rk]; }
            }
            unset($rule);
            $out[$key] = [
                'label' => $v['label'],
                'type' => $key,
                'driver' => $v['driver'],
                'rules' => $rules,
                'capability' => self::capability($key),
                'examples' => $ex,
                'example_config' => self::exampleConfig($key),
                'help' => self::help($key),
            ];
        }
        return $out;
    }

    /**
     * 配置体检：拒绝明文口令键；必需字段可由 secrets 引用顶替（DB 类 host/database 可为占位）。
     * @return array{0:bool,1:string}
     */
    public static function validateConfig(string $type, array $config): array
    {
        $t = self::normalize($type);
        if ($t === null) { return [false, '未知数据源类型: ' . $type]; }
        foreach (array_keys($config) as $k) {
            $kl = strtolower((string) $k);
            $plainKeys = ['password', 'passwd', 'pass', 'secret', 'api_key', 'apikey', 'token',
                          'access_token', 'private_key'];
            if (in_array($kl, $plainKeys, true)
                || (preg_match('/(password|passwd|secret|token)$/', $kl)
                    && !str_ends_with($kl, '_key') && !str_ends_with($kl, '_ref'))) {
                return [false, '禁止在配置中写明文凭据：' . $k . '（请改用 *_key / *_ref 引用 secrets.ini）'];
            }
        }
        foreach (self::rules($t) as $k => $rule) {
            if (empty($rule['required'])) { continue; }
            $v = $config[$k] ?? '';
            if (is_string($v) && trim($v) === '') {
                return [false, '缺少必填配置: ' . $k . '（' . ($rule['desc'] ?? '') . '）'];
            }
        }
        if (in_array($t, ['pgsql', 'mysql', 'mssql', 'sqlite'], true)) {
            if (trim((string) ($config['table'] ?? '')) === '' && trim((string) ($config['sql'] ?? '')) === '') {
                return [false, 'DB 类数据源需配置 table 或 sql'];
            }
        }
        if ($t === 'dataset') {
            $dt = (string) ($config['datasetType'] ?? '');
            $hasPath = trim((string) ($config['path'] ?? '')) !== '';
            if (in_array($dt, ['CSV', 'TXT'], true)
                && !$hasPath && trim((string) ($config['inlineContent'] ?? '')) === '') {
                return [false, 'CSV/TXT 数据集需配置 path 或 inlineContent'];
            }
            if ($dt === 'XML' && !$hasPath && trim((string) ($config['xmlContent'] ?? '')) === '') {
                return [false, 'XML 数据集需配置 path 或 xmlContent'];
            }
            if ($dt === '内置数据集' && empty($config['datasetRows'])) {
                return [false, '内置数据集需配置 datasetRows'];
            }
        }
        return [true, ''];
    }
}
