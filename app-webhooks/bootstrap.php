<?php
declare(strict_types=1);

const APP_ROOT = __DIR__;
const CONFIG_FILE = APP_ROOT . '/data/config.php';

ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    ini_set('session.cookie_secure', '1');
}
session_name('urbanna_webhooks');
session_start();

function config(): array {
    if (!is_file(CONFIG_FILE)) return [];
    $value = require CONFIG_FILE;
    return is_array($value) ? $value : [];
}

function configured(): bool {
    $cfg = config();
    return isset($cfg['username'], $cfg['password_hash']);
}

function logged_in(): bool {
    return !empty($_SESSION['authenticated']);
}

function require_login(bool $api = false): void {
    if (logged_in()) return;
    if ($api) json_response(['message' => 'Sessão expirada.'], 401);
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/app-webhooks/index.php')), '/');
    header('Location: ' . ($base ?: '') . '/index.php?action=login'); exit;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function verify_csrf(): void {
    $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419); exit('Sessão inválida. Atualize a página.');
    }
}

function save_config(array $value): void {
    $dir = dirname(CONFIG_FILE);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível criar a pasta data.');
    $php = "<?php\nreturn " . var_export($value, true) . ";\n";
    $tmp = CONFIG_FILE . '.' . bin2hex(random_bytes(5)) . '.tmp';
    if (file_put_contents($tmp, $php, LOCK_EX) === false) throw new RuntimeException('Não foi possível salvar a configuração.');
    @chmod($tmp, 0640);
    if (!rename($tmp, CONFIG_FILE)) { @unlink($tmp); throw new RuntimeException('Não foi possível ativar a configuração.'); }
}

function json_response(array $value, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function input_json(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) json_response(['message' => 'JSON inválido.'], 400);
    return $data;
}

function sql_value(string $value): string {
    return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $value) . "'";
}

function webhook_sources(): array {
    return [
        'app_crm'=>['table'=>'webhooks_app_crm','label'=>'App CRM Webhooks'],
        'bling'=>['table'=>'webhooks_bling','label'=>'Bling Webhooks'],
        'geral'=>['table'=>'webhooks_geral','label'=>'Geral Webhooks'],
        'shopify'=>['table'=>'webhooks_shopify','label'=>'Shopify Webhooks'],
        'tagplus'=>['table'=>'webhooks_tagplus','label'=>'Tagplus Webhooks'],
        'tiny'=>['table'=>'webhooks_tiny','label'=>'Tiny Webhooks'],
        'vtex'=>['table'=>'webhooks_vtex','label'=>'Vtex Webhooks'],
    ];
}

function n8n_query(string $query): array {
    $cfg = config();
    if (empty($cfg['n8n_url'])) {
        throw new RuntimeException('Configure o endpoint do n8n em Configurações.');
    }
    if (!function_exists('curl_init')) throw new RuntimeException('A extensão PHP cURL não está instalada.');
    $url = trim((string)$cfg['n8n_url']);
    if (str_contains($url, '/webhook-test/')) $url = str_replace('/webhook-test/', '/webhook/', $url);
    if (str_ends_with($url, '/mysql-execute-query')) $url = preg_replace('~/mysql-execute-query$~', '/mysql', $url);
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if (!empty($cfg['n8n_api_key'])) $headers[] = 'x-api-key: ' . $cfg['n8n_api_key'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode(['database'=>'lojaur05_webhooks','query'=>$query], JSON_UNESCAPED_UNICODE),
    ]);
    $body = curl_exec($ch); $error = curl_error($ch); $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($body === false) throw new RuntimeException('Falha ao acessar o n8n: ' . $error);
    $data = json_decode($body, true);
    if ($status < 200 || $status >= 300) {
        $message = is_array($data) ? ($data['error'] ?? $data['message'] ?? $data['response']['error'] ?? null) : null;
        throw new RuntimeException($message ?: "n8n respondeu {$status}");
    }
    if (is_array($data) && array_is_list($data) && count($data) === 1 && is_array($data[0])) return $data[0];
    return is_array($data) ? $data : [];
}

function n8n_call(string $action, array $input = []): array {
    $cfg=config();
    if (empty($cfg['n8n_url']) && !empty($cfg['demo_mode'])) return demo_action($action,$input);
    $sources=webhook_sources();
    $date=[];
    if(!empty($input['from']))$date[]='recebido_em >= '.sql_value(str_replace('T',' ',substr($input['from'],0,19)));
    if(!empty($input['to']))$date[]='recebido_em <= '.sql_value(str_replace('T',' ',substr($input['to'],0,19)));
    $dateSql=$date?' WHERE '.implode(' AND ',$date):'';

    if($action==='summary'){
        $parts=[];
        foreach($sources as $source=>$meta){$parts[]="SELECT ".sql_value($source)." source, tipo_evento, COUNT(*) total, SUM(processado=1) processed FROM `{$meta['table']}`{$dateSql} GROUP BY tipo_evento";}
        $result=n8n_query(implode(' UNION ALL ',$parts)); $rows=$result['rows']??[]; $groups=[];$total=0;$processed=0;
        $status=(string)($input['status']??'recebido');
        foreach($rows as $row){
            $source=$row['source'];$all=(int)$row['total'];$done=(int)$row['processed'];$pending=max(0,$all-$done);
            $total+=$all;$processed+=$done;
            $count=$status==='processado'?$done:($status==='recebido'?$pending:$all);
            if($count<=0)continue;
            if(!isset($groups[$source]))$groups[$source]=['source'=>$source,'label'=>$sources[$source]['label'],'total'=>0,'events'=>[]];
            $groups[$source]['total']+=$count;$groups[$source]['events'][]=['type'=>$row['tipo_evento']?:'(sem tipo)','count'=>$count];
        }
        return ['groups'=>array_values($groups),'totals'=>['total'=>$total,'processed'=>$processed,'pending'=>$total-$processed]];
    }
    if($action==='list'){
        $source=(string)($input['source']??''); if(!isset($sources[$source]))throw new RuntimeException('Origem inválida.'); $table=$sources[$source]['table'];
        $where=['tipo_evento='.sql_value((string)($input['type']??''))]; if(($input['status']??'')==='processado')$where[]='processado=1'; elseif(($input['status']??'')==='recebido')$where[]='processado=0';
        if(!empty($input['from']))$where[]='recebido_em >= '.sql_value(str_replace('T',' ',substr($input['from'],0,19))); if(!empty($input['to']))$where[]='recebido_em <= '.sql_value(str_replace('T',' ',substr($input['to'],0,19)));
        $page=max(1,(int)($input['page']??1));$size=min(100,max(1,(int)($input['pageSize']??20)));$offset=($page-1)*$size;$whereSql=implode(' AND ',$where);
        $count=n8n_query("SELECT COUNT(*) total FROM `{$table}` WHERE {$whereSql}");$total=(int)($count['rows'][0]['total']??0);
        $result=n8n_query("SELECT id,tipo_evento,processado,recebido_em,data FROM `{$table}` WHERE {$whereSql} ORDER BY recebido_em DESC LIMIT {$size} OFFSET {$offset}");
        $items=[];foreach($result['rows']??[] as $row){$payload=json_decode($row['data']??'{}',true)?:[];$items[]=['id'=>$row['id'],'source'=>$source,'type'=>$row['tipo_evento'],'resource'=>$payload['resource']??$payload['event']??$row['tipo_evento'],'externalId'=>$payload['id']??$payload['data']['id']??$row['id'],'account'=>'','status'=>((int)$row['processado']===1?'processado':'recebido'),'receivedAt'=>$row['recebido_em']];}
        return ['items'=>$items,'pagination'=>['page'=>$page,'pageSize'=>$size,'total'=>$total,'pages'=>max(1,(int)ceil($total/$size))]];
    }
    if($action==='update'){
        $source=(string)($input['source']??'');if(!isset($sources[$source]))throw new RuntimeException('Origem inválida.');$id=(string)($input['id']??'');if($id==='')throw new RuntimeException('ID inválido.');$done=($input['status']??'')==='processado'?1:0;
        $result=n8n_query("UPDATE `{$sources[$source]['table']}` SET processado={$done} WHERE id=".sql_value($id)." LIMIT 1");return ['id'=>$id,'source'=>$source,'status'=>$done?'processado':'recebido','updated'=>(int)($result['affected_rows']??0)>0];
    }
    throw new RuntimeException('Ação inválida.');
}

function demo_action(string $action, array $input): array {
    $groups = [
        ['source'=>'bling','label'=>'Bling Webhooks','total'=>18687,'events'=>[['type'=>'order.updated','count'=>8758],['type'=>'invoice.updated','count'=>4791],['type'=>'order.created','count'=>2733],['type'=>'invoice.created','count'=>2405]]],
        ['source'=>'shopify','label'=>'Shopify Webhooks','total'=>1918,'events'=>[['type'=>'orders_create','count'=>1021],['type'=>'orders_paid','count'=>897]]],
        ['source'=>'tagplus','label'=>'Tagplus Webhooks','total'=>190,'events'=>[['type'=>'produto_apagado','count'=>178],['type'=>'produto_categoria_criado','count'=>6],['type'=>'cliente_apagado','count'=>3]]],
        ['source'=>'vtex','label'=>'Vtex Webhooks','total'=>7,'events'=>[['type'=>'ready-for-handling','count'=>6],['type'=>'canceled','count'=>1]]],
    ];
    $_SESSION['demo_processed'] ??= [];
    if ($action === 'summary') {
        $total = array_sum(array_column($groups, 'total')); $done = count($_SESSION['demo_processed']);
        return ['groups'=>$groups,'totals'=>['total'=>$total,'processed'=>$done,'pending'=>max(0,$total-$done)],'demo'=>true];
    }
    if ($action === 'list') {
        $page=max(1,(int)($input['page']??1)); $size=min(100,max(1,(int)($input['pageSize']??20))); $count=0;
        foreach ($groups as $g) if ($g['source']===($input['source']??'')) foreach ($g['events'] as $e) if ($e['type']===($input['type']??'')) $count=$e['count'];
        $items=[]; for($i=0;$i<min($count,200);$i++){ $id=($input['source']??'webhook').'-'.($input['type']??'event').'-'.($i+1); $status=in_array($id,$_SESSION['demo_processed'],true)?'processado':'recebido'; if(!empty($input['status'])&&$status!==$input['status'])continue; $items[]=['id'=>$id,'source'=>$input['source']??'','type'=>$input['type']??'','resource'=>explode('.',$input['type']??'evento')[0],'externalId'=>(string)(27584683217-$i*173),'account'=>['49.308.285/0001-11','53.073.691/0001-10','23.927.120/0001-34'][$i%3],'status'=>$status,'receivedAt'=>date(DATE_ATOM,time()-$i*653)]; }
        $slice=array_slice($items,($page-1)*$size,$size); return ['items'=>$slice,'pagination'=>['page'=>$page,'pageSize'=>$size,'total'=>$count,'pages'=>max(1,(int)ceil($count/$size))],'demo'=>true];
    }
    if ($action === 'update') { $id=(string)($input['id']??''); $status=$input['status']??''; if(!$id||!in_array($status,['recebido','processado'],true))throw new RuntimeException('Atualização inválida.'); $_SESSION['demo_processed']=array_values(array_diff($_SESSION['demo_processed'],[$id])); if($status==='processado')$_SESSION['demo_processed'][]=$id; return ['id'=>$id,'status'=>$status,'updated'=>true,'demo'=>true]; }
    throw new RuntimeException('Ação inválida.');
}

