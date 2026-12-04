<?php
require __DIR__ . '/bootstrap.php';
$action = $_GET['action'] ?? '';
$error = '';
$appPath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/app-webhooks/index.php')), '/');
function app_url(string $file = ''): string { global $appPath; return ($appPath ?: '') . '/' . ltrim($file, '/'); }

if (!configured()) $action = 'setup';
if ($action === 'logout') { session_destroy(); header('Location: ' . app_url('index.php?action=login')); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if ($action === 'setup' && !configured()) {
            $user=trim($_POST['username']??''); $pass=$_POST['password']??'';
            if(strlen($user)<3||strlen($pass)<8||$pass!==($_POST['confirm']??'')) throw new RuntimeException('Use um usuário com 3 caracteres e uma senha igual nos dois campos, com pelo menos 8 caracteres.');
            save_config(['username'=>$user,'password_hash'=>password_hash($pass,PASSWORD_DEFAULT),'n8n_url'=>trim($_POST['n8n_url']??''),'n8n_api_key'=>trim($_POST['n8n_api_key']??''),'demo_mode'=>isset($_POST['demo_mode'])]);
            session_regenerate_id(true); $_SESSION['authenticated']=true; header('Location: ' . app_url('index.php')); exit;
        }
        if ($action === 'login') {
            $cfg=config(); if(!hash_equals((string)$cfg['username'],(string)($_POST['username']??''))||!password_verify($_POST['password']??'',$cfg['password_hash'])) throw new RuntimeException('Usuário ou senha inválidos.');
            session_regenerate_id(true); $_SESSION['authenticated']=true; header('Location: ' . app_url('index.php')); exit;
        }
        if ($action === 'settings') {
            require_login(); $cfg=config(); $newPass=$_POST['new_password']??'';
            if($newPass!==''&&strlen($newPass)<8)throw new RuntimeException('A nova senha deve ter pelo menos 8 caracteres.');
            $cfg['username']=trim($_POST['username']??$cfg['username']); $cfg['n8n_url']=trim($_POST['n8n_url']??''); $cfg['demo_mode']=isset($_POST['demo_mode']);
            if(isset($_POST['clear_api_key']))$cfg['n8n_api_key']=''; elseif(trim($_POST['n8n_api_key']??'')!=='')$cfg['n8n_api_key']=trim($_POST['n8n_api_key']); if($newPass!=='')$cfg['password_hash']=password_hash($newPass,PASSWORD_DEFAULT);
            save_config($cfg); $success='Configurações salvas.';
        }
    } catch(Throwable $e) { $error=$e->getMessage(); }
}

function page_head(string $title): void { ?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#111827"><title><?=htmlspecialchars($title)?> · Urbanna</title><link rel="stylesheet" href="<?=htmlspecialchars(app_url('style.php?v=6'))?>"></head><body><?php }

if ($action==='setup'||$action==='login'||$action==='settings') {
    if($action==='settings')require_login(); $cfg=config(); page_head($action==='setup'?'Configuração inicial':($action==='login'?'Entrar':'Configurações')); ?>
    <main class="auth-shell"><section class="auth-card"><div class="logo"><b>U</b><span>URBANNA</span></div>
    <p class="eyebrow"><?= $action==='setup'?'PRIMEIRO ACESSO':($action==='login'?'ACESSO RESTRITO':'PAINEL') ?></p><h1><?= $action==='setup'?'Configure o sistema':($action==='login'?'Entrar':'Configurações') ?></h1>
    <?php if($error):?><div class="alert error"><?=htmlspecialchars($error)?></div><?php endif;?><?php if(!empty($success)):?><div class="alert success"><?=htmlspecialchars($success)?></div><?php endif;?>
    <form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf_token())?>">
      <label>Usuário<input name="username" required minlength="3" value="<?=htmlspecialchars($cfg['username']??'urbanna')?>"></label>
      <?php if($action==='login'):?><label>Senha<input type="password" name="password" required autofocus></label>
      <?php else:?><label><?= $action==='setup'?'Senha':'Nova senha (deixe vazio para manter)' ?><input type="password" name="<?= $action==='setup'?'password':'new_password' ?>" <?= $action==='setup'?'required minlength="8"':'' ?>></label>
      <?php if($action==='setup'):?><label>Confirmar senha<input type="password" name="confirm" required minlength="8"></label><?php endif;?>
      <label>Endpoint do n8n<input type="url" name="n8n_url" placeholder="https://flow.urbanna.com.br/webhook/mysql" value="<?=htmlspecialchars($cfg['n8n_url']??'')?>"></label>
      <label>API key do n8n (opcional)<input type="password" name="n8n_api_key" placeholder="<?= $action==='settings'&&!empty($cfg['n8n_api_key'])?'Configurada — deixe vazio para manter':'Deixe vazio para este fluxo sem autenticação' ?>"></label>
      <?php if($action==='settings'&&!empty($cfg['n8n_api_key'])):?><label class="checkline"><input type="checkbox" name="clear_api_key"> Remover a API key salva</label><?php endif;?>
      <label class="checkline"><input type="checkbox" name="demo_mode" <?=!isset($cfg['demo_mode'])||!empty($cfg['demo_mode'])?'checked':''?>> Usar dados de demonstração enquanto o n8n não estiver configurado</label><?php endif;?>
      <button class="primary" type="submit"><?= $action==='setup'?'Criar acesso':($action==='login'?'Entrar':'Salvar configurações') ?></button>
    </form><?php if($action==='settings'):?><a class="back" href="<?=htmlspecialchars(app_url('index.php'))?>">Voltar ao painel</a><?php endif;?></section></main></body></html><?php exit;
}

require_login(); page_head('Webhooks'); ?>
<div class="app"><aside id="sidebar"><div class="logo"><b>U</b><span>URBANNA</span></div><nav><a class="active" href="<?=htmlspecialchars(app_url('index.php'))?>">⌁ <span>Webhooks</span></a><a href="<?=htmlspecialchars(app_url('index.php?action=settings'))?>">⚙ <span>Configurações</span></a><a href="<?=htmlspecialchars(app_url('index.php?action=logout'))?>">↪ <span>Sair</span></a></nav><small><i></i><span id="connection">Verificando conexão</span></small></aside>
<main><header><button class="menu" id="menu">☰</button><div><p class="eyebrow">OPERAÇÕES</p><h1>Webhooks</h1></div><button class="refresh" id="refresh">Atualizar</button></header><section class="content"><div class="stats"><article><span>Total de eventos</span><strong id="total">—</strong><small>no período</small></article><article><span>Não processados</span><strong id="pending">—</strong><small>aguardando revisão</small></article><article><span>Processados</span><strong id="processed">—</strong><small>concluídos</small></article></div><div class="toolbar"><label class="search">⌕ <input id="search" placeholder="Buscar origem ou evento"></label><select id="status"><option value="recebido" selected>Não processados</option><option value="processado">Processados</option><option value="">Todos os status</option></select><select id="period"><option value="7" selected>Últimos 7 dias</option><option value="14">Últimos 14 dias</option><option value="30">Últimos 30 dias</option><option value="90">Últimos 90 dias</option><option value="custom">Personalizado</option></select><button id="toggleDates">Data e hora</button></div><div class="dates" id="dates" hidden><label>De<input type="datetime-local" id="from"></label><label>Até<input type="datetime-local" id="to"></label><button id="clearDates">Limpar</button><button class="dark" id="applyDates">Aplicar</button></div><div class="heading"><div><p class="eyebrow">VISÃO GERAL</p><h2>Eventos por origem</h2></div><span id="found"></span></div><div class="grid" id="grid"><div class="loading">Carregando eventos…</div></div></section></main></div>
<dialog id="dialog"><div class="dialog-head"><div><p class="eyebrow" id="dialogSource"></p><h2 id="dialogTitle"></h2></div><button id="close">×</button></div><div class="dialog-bar"><span id="dialogCount"></span><span id="dialogStatus"></span></div><div id="eventList" class="event-list"></div><div class="pagination"><button id="prev">Anterior</button><span id="page"></span><button id="next">Próxima</button></div></dialog><div class="toast" id="toast"></div><script>window.APP_CSRF=<?=json_encode(csrf_token())?>;window.APP_BASE=<?=json_encode(app_url(''))?>;</script><script src="<?=htmlspecialchars(app_url('app-js.php?v=6'))?>"></script></body></html>

