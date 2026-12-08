<?php
/**
 * C Dojo - configuração do banco. O instalador (install.php) cria
 * data/config.php com estes campos. Nunca publique esse arquivo.
 */
return array(
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'NOME_DO_BANCO',
    'db_user' => 'USUARIO',
    'db_pass' => 'SENHA',
    'secret'  => 'GERADO_AUTOMATICAMENTE',   // usado p/ HMAC (limite de tentativas por IP)
    'tz'      => 'America/Sao_Paulo',
    'legacy_full_bank' => false,             // true = mantém bank.json completo na raiz (só p/ app antigo v2.4.x)
);
