<?php
require __DIR__ . '/bootstrap.php';
require_login(true);
try {
    $action=$_GET['action']??'';
    if($action==='health')json_response(['ok'=>true,'configured'=>!empty(config()['n8n_url'])&&!empty(config()['n8n_api_key']),'demoMode'=>!empty(config()['demo_mode'])]);
    if($action==='summary')json_response(n8n_call('summary',['from'=>$_GET['from']??'','to'=>$_GET['to']??'']));
    if($action==='list')json_response(n8n_call('list',array_intersect_key($_GET,array_flip(['source','type','status','from','to','page','pageSize']))));
    if($action==='update'){ if($_SERVER['REQUEST_METHOD']!=='PATCH')json_response(['message'=>'Método inválido.'],405); $token=$_SERVER['HTTP_X_CSRF_TOKEN']??''; if(!hash_equals(csrf_token(),$token))json_response(['message'=>'Sessão inválida.'],419); $body=input_json(); json_response(n8n_call('update',['id'=>$body['id']??'','status'=>$body['status']??''])); }
    json_response(['message'=>'Ação não encontrada.'],404);
} catch(Throwable $e){ json_response(['message'=>$e->getMessage()],500); }

