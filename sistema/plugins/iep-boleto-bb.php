<?php
/**
 * Plugin Name: IEP Boleto Banco do Brasil
 * Description: Boleto registrado do Banco do Brasil (API Cobrança v2) com Pix no boleto. Registra o boleto no checkout, mostra linha digitável e Pix, envia por e-mail, consulta o pagamento a cada 30 minutos e libera a matrícula automaticamente. Inclui modo de simulação visível só para a gestão.
 * Version: 1.0.0
 * Author: IEP Sistema de Ensino
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

if (!defined('ABSPATH')) exit;

define('IEP_BB_ID', 'iep_boleto_bb');

/* =========================================================
 * Configuração
 * ======================================================= */

function iep_bb_cfg($k = null, $padrao = '') {
    $o = get_option('woocommerce_' . IEP_BB_ID . '_settings', array());
    if ($k === null) return is_array($o) ? $o : array();
    return isset($o[$k]) && $o[$k] !== '' ? $o[$k] : $padrao;
}

function iep_bb_ambiente() { return iep_bb_cfg('ambiente', 'simulacao'); }

function iep_bb_urls() {
    if (iep_bb_ambiente() === 'producao') {
        return array(
            'oauth' => iep_bb_cfg('url_oauth_prod', 'https://oauth.bb.com.br/oauth/token'),
            'api'   => untrailingslashit(iep_bb_cfg('url_api_prod', 'https://api.bb.com.br/cobrancas/v2')),
        );
    }
    return array(
        'oauth' => iep_bb_cfg('url_oauth_hm', 'https://oauth.hm.bb.com.br/oauth/token'),
        'api'   => untrailingslashit(iep_bb_cfg('url_api_hm', 'https://api.hm.bb.com.br/cobrancas/v2')),
    );
}

function iep_bb_log($msg, $nivel = 'info') {
    if (function_exists('wc_get_logger')) wc_get_logger()->log($nivel, $msg, array('source' => 'iep-boleto-bb'));
}

function iep_bb_e_gestor() {
    return current_user_can('manage_woocommerce') || current_user_can('iep_gerir_escola');
}

/* =========================================================
 * Cálculos do boleto (FEBRABAN / BB, convênio de 7 dígitos)
 * ======================================================= */

function iep_bb_mod10($n) {
    $soma = 0; $peso = 2;
    for ($i = strlen($n) - 1; $i >= 0; $i--) {
        $p = (int) $n[$i] * $peso;
        $soma += $p > 9 ? intdiv($p, 10) + $p % 10 : $p;
        $peso = $peso === 2 ? 1 : 2;
    }
    $r = $soma % 10;
    return $r === 0 ? 0 : 10 - $r;
}

/** DV geral do código de barras (módulo 11, pesos 2 a 9). */
function iep_bb_mod11_barras($n) {
    $soma = 0; $peso = 2;
    for ($i = strlen($n) - 1; $i >= 0; $i--) {
        $soma += (int) $n[$i] * $peso;
        $peso = $peso === 9 ? 2 : $peso + 1;
    }
    $dv = 11 - ($soma % 11);
    return ($dv === 0 || $dv === 10 || $dv === 11) ? 1 : $dv;
}

/** Fator de vencimento (base 07/10/1997, reiniciado em 1000 após 9999 – a partir de 22/02/2025). */
function iep_bb_fator($data_ymd) {
    $dias = (int) floor((strtotime($data_ymd . ' 12:00:00 UTC') - strtotime('1997-10-07 12:00:00 UTC')) / 86400);
    while ($dias > 9999) $dias -= 9000;
    return str_pad((string) $dias, 4, '0', STR_PAD_LEFT);
}

/** Nosso número de 17 posições para convênio de 7 dígitos: convênio + sequencial de 10. */
function iep_bb_nosso_numero($convenio, $seq) {
    return str_pad(preg_replace('/\D/', '', $convenio), 7, '0', STR_PAD_LEFT) . str_pad((string) $seq, 10, '0', STR_PAD_LEFT);
}

function iep_bb_codigo_barras($nosso17, $carteira, $valor, $venc_ymd) {
    $livre = '000000' . $nosso17 . str_pad((string) (int) $carteira, 2, '0', STR_PAD_LEFT);
    $v = str_pad((string) round($valor * 100), 10, '0', STR_PAD_LEFT);
    $sem_dv = '0019' . iep_bb_fator($venc_ymd) . $v . $livre;
    return substr($sem_dv, 0, 4) . iep_bb_mod11_barras($sem_dv) . substr($sem_dv, 4);
}

function iep_bb_linha_digitavel($b) {
    $c1 = substr($b, 0, 4) . substr($b, 19, 5);
    $c2 = substr($b, 24, 10);
    $c3 = substr($b, 34, 10);
    return $c1 . iep_bb_mod10($c1) . $c2 . iep_bb_mod10($c2) . $c3 . iep_bb_mod10($c3) . $b[4] . substr($b, 5, 14);
}

function iep_bb_formatar_linha($l) {
    $l = preg_replace('/\D/', '', (string) $l);
    if (strlen($l) !== 47) return $l;
    return substr($l, 0, 5) . '.' . substr($l, 5, 5) . ' ' . substr($l, 10, 5) . '.' . substr($l, 15, 6) . ' '
        . substr($l, 21, 5) . '.' . substr($l, 26, 6) . ' ' . $l[32] . ' ' . substr($l, 33);
}

/** Converte linha digitável (47) em código de barras (44). */
function iep_bb_linha_para_barras($l) {
    $l = preg_replace('/\D/', '', (string) $l);
    if (strlen($l) !== 47) return '';
    return substr($l, 0, 4) . $l[32] . substr($l, 33, 14) . substr($l, 4, 5) . substr($l, 10, 10) . substr($l, 21, 10);
}

/** Código de barras Intercalado 2 de 5 em HTML (sem imagens externas). */
function iep_bb_barras_html($codigo) {
    $codigo = preg_replace('/\D/', '', (string) $codigo);
    if (strlen($codigo) % 2) $codigo = '0' . $codigo;
    $pad = array('00110', '10001', '01001', '11000', '00101', '10100', '01100', '00011', '10010', '01010');
    $seq = array(array(1, 0), array(0, 0), array(1, 0), array(0, 0)); // início: barra/espaço estreitos
    for ($i = 0; $i < strlen($codigo); $i += 2) {
        $a = $pad[(int) $codigo[$i]]; $b = $pad[(int) $codigo[$i + 1]];
        for ($j = 0; $j < 5; $j++) { $seq[] = array(1, (int) $a[$j]); $seq[] = array(0, (int) $b[$j]); }
    }
    $seq[] = array(1, 1); $seq[] = array(0, 0); $seq[] = array(1, 0); // fim
    $h = '<div class="bb-barras" aria-label="Código de barras">';
    foreach ($seq as $s) $h .= '<span style="width:' . ($s[1] ? 3 : 1) . 'px;background:' . ($s[0] ? '#000' : '#fff') . '"></span>';
    return $h . '</div>';
}

/* =========================================================
 * API Cobrança v2
 * ======================================================= */

add_action('http_api_curl', function ($h, $args, $url) {
    $cert = iep_bb_cfg('mtls_cert'); $chave = iep_bb_cfg('mtls_key');
    if ($cert && $chave && strpos($url, '.bb.com.br') !== false && is_readable($cert) && is_readable($chave)) {
        curl_setopt($h, CURLOPT_SSLCERT, $cert);
        curl_setopt($h, CURLOPT_SSLKEY, $chave);
    }
}, 10, 3);

function iep_bb_token($forcar = false) {
    $amb = iep_bb_ambiente();
    $chave = 'iep_bb_token_' . $amb;
    if (!$forcar && ($t = get_transient($chave))) return $t;
    $id = iep_bb_cfg('client_id'); $sec = iep_bb_cfg('client_secret');
    if (!$id || !$sec) return new WP_Error('bb_cfg', 'Credenciais do Banco do Brasil não configuradas.');
    $r = wp_remote_post(iep_bb_urls()['oauth'], array(
        'timeout' => 30,
        'headers' => array('Authorization' => 'Basic ' . base64_encode($id . ':' . $sec),
                           'Content-Type' => 'application/x-www-form-urlencoded'),
        'body'    => array('grant_type' => 'client_credentials',
                           'scope' => 'cobrancas.boletos-requisicao cobrancas.boletos-info'),
    ));
    if (is_wp_error($r)) return $r;
    $c = wp_remote_retrieve_response_code($r);
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if ($c !== 200 || empty($j['access_token'])) {
        iep_bb_log('OAuth BB falhou (' . $c . '): ' . wp_remote_retrieve_body($r), 'error');
        return new WP_Error('bb_oauth', 'O Banco do Brasil recusou as credenciais (código ' . $c . ').');
    }
    set_transient($chave, $j['access_token'], max(60, (int) ($j['expires_in'] ?? 600) - 60));
    return $j['access_token'];
}

function iep_bb_req($metodo, $caminho, $corpo = null, $query = array(), $tentativa = 1) {
    $tok = iep_bb_token();
    if (is_wp_error($tok)) return $tok;
    $query = array_merge(array('gw-dev-app-key' => iep_bb_cfg('app_key')), $query);
    $args = array('method' => $metodo, 'timeout' => 30,
                  'headers' => array('Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json', 'Accept' => 'application/json'));
    if ($corpo !== null) $args['body'] = wp_json_encode($corpo);
    $r = wp_remote_request(add_query_arg(array_map('rawurlencode', $query), iep_bb_urls()['api'] . $caminho), $args);
    if (is_wp_error($r)) return $r;
    $c = wp_remote_retrieve_response_code($r);
    if ($c === 401 && $tentativa === 1) { iep_bb_token(true); return iep_bb_req($metodo, $caminho, $corpo, $query, 2); }
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if ($c < 200 || $c >= 300) {
        iep_bb_log("BB $metodo $caminho ($c): " . wp_remote_retrieve_body($r), 'error');
        $msg = '';
        foreach (array('erros', 'errors') as $k) if (!empty($j[$k][0])) { $e = $j[$k][0]; $msg = $e['mensagem'] ?? ($e['message'] ?? ($e['textoMensagem'] ?? '')); }
        return new WP_Error('bb_api', 'Banco do Brasil: ' . ($msg ?: 'erro ' . $c));
    }
    return is_array($j) ? $j : array();
}

/* =========================================================
 * Pagador
 * ======================================================= */

function iep_bb_doc_valido($d) {
    $d = preg_replace('/\D/', '', (string) $d);
    if (strlen($d) === 14) return !preg_match('/^(\d)\1+$/', $d);
    if (strlen($d) !== 11 || preg_match('/^(\d)\1+$/', $d)) return false;
    for ($t = 9; $t < 11; $t++) {
        $s = 0;
        for ($i = 0; $i < $t; $i++) $s += (int) $d[$i] * ($t + 1 - $i);
        if ((int) $d[$t] !== ((10 * $s) % 11) % 10) return false;
    }
    return true;
}

/** Responsável financeiro: o próprio usuário ou, para aluno menor, o responsável vinculado. */
function iep_bb_responsavel($uid) {
    if (!$uid) return array(0, '');
    $cpf = preg_replace('/\D/', '', (string) get_user_meta($uid, 'iep_cpf', true));
    if ($cpf) return array($uid, $cpf);
    if (function_exists('iep_tabela')) {
        global $wpdb;
        $rid = (int) $wpdb->get_var($wpdb->prepare('SELECT responsavel_id FROM ' . iep_tabela('vinculos') . ' WHERE aluno_id=%d ORDER BY responsavel_id LIMIT 1', $uid));
        if ($rid) {
            $rc = preg_replace('/\D/', '', (string) get_user_meta($rid, 'iep_cpf', true));
            if ($rc) return array($rid, $rc);
        }
    }
    return array($uid, '');
}

function iep_bb_pagador($order, $doc_form = '') {
    list($pid, $doc) = iep_bb_responsavel((int) $order->get_user_id());
    $doc_form = preg_replace('/\D/', '', (string) $doc_form);
    if ($doc_form) $doc = $doc_form;
    if (!$doc) $doc = preg_replace('/\D/', '', (string) $order->get_meta('_billing_cpf'));
    if (!iep_bb_doc_valido($doc)) return new WP_Error('bb_doc', 'Informe um CPF ou CNPJ válido de quem vai pagar o boleto.');
    $u = $pid ? get_userdata($pid) : null;
    $nome = ($u && $pid !== (int) $order->get_user_id()) ? $u->display_name : trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    if (!$nome && $u) $nome = $u->display_name;
    $cidade = $order->get_billing_city() ?: ($order->get_user_id() ? get_user_meta($order->get_user_id(), 'iep_cidade', true) : '');
    $cep = preg_replace('/\D/', '', (string) $order->get_billing_postcode());
    $tel = preg_replace('/\D/', '', (string) ($order->get_billing_phone() ?: ($u ? get_user_meta($u->ID, 'iep_whatsapp', true) : '')));
    $limpa = function ($s, $n) { return mb_substr(trim(preg_replace('/\s+/', ' ', remove_accents((string) $s))), 0, $n); };
    return array(
        'tipoInscricao'   => strlen($doc) === 14 ? 2 : 1,
        'numeroInscricao' => (int) $doc,
        'nome'            => $limpa($nome ?: 'Aluno IEP', 60),
        'endereco'        => $limpa($order->get_billing_address_1() ?: 'Nao informado', 60),
        'cep'             => (int) ($cep && strlen($cep) === 8 ? $cep : preg_replace('/\D/', '', iep_bb_cfg('cep_padrao', '15700000'))),
        'cidade'          => $limpa($cidade ?: iep_bb_cfg('cidade_padrao', 'Jales'), 30),
        'bairro'          => $limpa($order->get_billing_address_2() ?: 'Centro', 30),
        'uf'              => strtoupper($order->get_billing_state() ?: iep_bb_cfg('uf_padrao', 'SP')),
        'telefone'        => substr($tel, 0, 15),
    );
}

/* =========================================================
 * Emissão
 * ======================================================= */

function iep_bb_proximo_seq() {
    global $wpdb;
    $wpdb->query("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('iep_bb_seq', '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1");
    wp_cache_delete('iep_bb_seq', 'options');
    wp_cache_delete('notoptions', 'options');
    return (int) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='iep_bb_seq'");
}

/** Registra o boleto (no BB ou simulado) e grava os dados no pedido. */
function iep_bb_emitir($order, $doc_form = '') {
    $pag = iep_bb_pagador($order, $doc_form);
    if (is_wp_error($pag)) return $pag;
    $dias = max(1, (int) iep_bb_cfg('dias_vencimento', 3));
    $venc = wp_date('Y-m-d', strtotime('+' . $dias . ' days', current_time('timestamp', true)));
    $valor = round((float) $order->get_total(), 2);
    if ($valor < 1) return new WP_Error('bb_valor', 'Valor do pedido inválido para boleto.');
    $amb = iep_bb_ambiente();
    $convenio = preg_replace('/\D/', '', iep_bb_cfg('convenio', $amb === 'simulacao' ? '1234567' : ''));
    if (strlen($convenio) !== 7) return new WP_Error('bb_cfg', 'Número do convênio de cobrança (7 dígitos) não configurado.');
    $nosso = iep_bb_nosso_numero($convenio, iep_bb_proximo_seq());
    $numero = '000' . $nosso;

    if ($amb === 'simulacao') {
        $barras = iep_bb_codigo_barras($nosso, iep_bb_cfg('carteira', 17), $valor, $venc);
        $res = array('numero' => $numero, 'linhaDigitavel' => iep_bb_linha_digitavel($barras), 'codigoBarraNumerico' => $barras, 'qrCode' => array());
    } else {
        $multa = (float) iep_bb_cfg('multa', 2); $juros = (float) iep_bb_cfg('juros', 1);
        $corpo = array(
            'numeroConvenio' => (int) $convenio,
            'numeroCarteira' => (int) iep_bb_cfg('carteira', 17),
            'numeroVariacaoCarteira' => (int) iep_bb_cfg('variacao', 35),
            'codigoModalidade' => 1,
            'dataEmissao' => wp_date('d.m.Y'),
            'dataVencimento' => wp_date('d.m.Y', strtotime($venc . ' 12:00:00')),
            'valorOriginal' => $valor,
            'valorAbatimento' => 0,
            'quantidadeDiasProtesto' => 0,
            'quantidadeDiasNegativacao' => 0,
            'indicadorAceiteTituloVencido' => 'S',
            'numeroDiasLimiteRecebimento' => max(1, (int) iep_bb_cfg('dias_apos_venc', 5)),
            'codigoAceite' => 'N',
            'codigoTipoTitulo' => (int) iep_bb_cfg('tipo_titulo', 2),
            'indicadorPermissaoRecebimentoParcial' => 'N',
            'numeroTituloBeneficiario' => substr('PED' . $order->get_id(), 0, 15),
            'campoUtilizacaoBeneficiario' => substr('PEDIDO ' . $order->get_id(), 0, 30),
            'numeroTituloCliente' => $numero,
            'mensagemBloquetoOcorrencia' => mb_substr(remove_accents(iep_bb_cfg('mensagem', 'Pagamento de curso - IEP Sistema de Ensino')), 0, 165),
            'desconto' => array('tipo' => 0),
            'jurosMora' => $juros > 0 ? array('tipo' => 2, 'porcentagem' => $juros) : array('tipo' => 0),
            'multa' => $multa > 0 ? array('tipo' => 2, 'data' => wp_date('d.m.Y', strtotime($venc . ' 12:00:00 +1 day')), 'porcentagem' => $multa) : array('tipo' => 0),
            'pagador' => $pag,
            'indicadorPix' => iep_bb_cfg('pix', 'yes') === 'yes' ? 'S' : 'N',
        );
        $res = iep_bb_req('POST', '/boletos', $corpo);
        if (is_wp_error($res)) return $res;
        if (empty($res['linhaDigitavel'])) return new WP_Error('bb_api', 'O Banco do Brasil não devolveu a linha digitável.');
    }
    $order->update_meta_data('_iep_bb_numero', $res['numero'] ?? $numero);
    $order->update_meta_data('_iep_bb_linha', preg_replace('/\D/', '', $res['linhaDigitavel']));
    $order->update_meta_data('_iep_bb_barras', $res['codigoBarraNumerico'] ?? iep_bb_linha_para_barras($res['linhaDigitavel']));
    $order->update_meta_data('_iep_bb_venc', $venc);
    $order->update_meta_data('_iep_bb_valor', $valor);
    $order->update_meta_data('_iep_bb_pix', $res['qrCode']['emv'] ?? '');
    $order->update_meta_data('_iep_bb_convenio', $convenio);
    $order->update_meta_data('_iep_bb_ambiente', $amb);
    $order->update_meta_data('_iep_bb_pagador', $pag['nome'] . ' – ' . ($pag['tipoInscricao'] === 1 ? 'CPF' : 'CNPJ') . ' ' . $pag['numeroInscricao']);
    $order->save();
    return $res;
}

/* =========================================================
 * Confirmação de pagamento e baixa
 * ======================================================= */

function iep_bb_verificar($order) {
    if (!$order || $order->get_payment_method() !== IEP_BB_ID || $order->is_paid()) return 'ignorado';
    $numero = $order->get_meta('_iep_bb_numero');
    if (!$numero) return 'sem boleto';
    if ($order->get_meta('_iep_bb_ambiente') === 'simulacao') return 'simulação: use o botão Simular pagamento';
    $r = iep_bb_req('GET', '/boletos/' . rawurlencode($numero), null, array('numeroConvenio' => $order->get_meta('_iep_bb_convenio')));
    if (is_wp_error($r)) return $r->get_error_message();
    $estado = (int) ($r['codigoEstadoTituloCobranca'] ?? 0);
    $pago = (float) ($r['valorPagoSacado'] ?? 0);
    $order->update_meta_data('_iep_bb_situacao', $estado);
    $order->update_meta_data('_iep_bb_consultado', current_time('mysql'));
    if ($estado === 6 || $pago > 0) {
        $order->add_order_note(sprintf('Boleto BB pago: R$ %s em %s.', number_format($pago ?: (float) $order->get_total(), 2, ',', '.'), $r['dataRecebimentoTitulo'] ?? 'data não informada'));
        $order->save();
        $order->payment_complete($numero);
        return 'pago';
    }
    $order->save();
    $limite = strtotime($order->get_meta('_iep_bb_venc') . ' 23:59:59') + DAY_IN_SECONDS * max(1, (int) iep_bb_cfg('dias_apos_venc', 5));
    if (time() > $limite + DAY_IN_SECONDS && in_array($estado, array(0, 1), true)) {
        $b = iep_bb_req('POST', '/boletos/' . rawurlencode($numero) . '/baixar', array('numeroConvenio' => (int) $order->get_meta('_iep_bb_convenio')));
        $order->update_status('cancelled', is_wp_error($b) ? 'Boleto vencido sem pagamento (baixa no BB não confirmada: ' . $b->get_error_message() . ').' : 'Boleto vencido sem pagamento: baixado no Banco do Brasil.');
        return 'cancelado';
    }
    return 'aguardando (situação BB ' . $estado . ')';
}

add_filter('cron_schedules', function ($s) {
    $s['iep_bb_30min'] = array('interval' => 30 * MINUTE_IN_SECONDS, 'display' => 'A cada 30 minutos (Boleto BB)');
    return $s;
});
add_action('init', function () {
    if (!wp_next_scheduled('iep_bb_cron')) wp_schedule_event(time() + 300, 'iep_bb_30min', 'iep_bb_cron');
});
register_deactivation_hook(__FILE__, function () { wp_clear_scheduled_hook('iep_bb_cron'); });
add_action('iep_bb_cron', function () {
    if (!function_exists('wc_get_orders') || iep_bb_ambiente() === 'simulacao') return;
    foreach (wc_get_orders(array('status' => array('on-hold', 'pending'), 'payment_method' => IEP_BB_ID, 'limit' => 60)) as $o) {
        iep_bb_verificar($o);
    }
});

/* =========================================================
 * Gateway WooCommerce
 * ======================================================= */

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) return;

    class IEP_Gateway_Boleto_BB extends WC_Payment_Gateway {
        public function __construct() {
            $this->id = IEP_BB_ID;
            $this->method_title = 'Boleto Banco do Brasil';
            $this->method_description = 'Boleto registrado na API Cobrança do Banco do Brasil, com Pix no boleto e confirmação automática do pagamento. Em <b>Simulação</b>, o boleto aparece só para a gestão e não tem valor bancário.';
            $this->has_fields = true;
            $this->supports = array('products');
            $this->init_form_fields();
            $this->init_settings();
            $this->title = $this->get_option('title', 'Boleto Banco do Brasil');
            $this->description = $this->get_option('description');
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array('title' => 'Ativar', 'type' => 'checkbox', 'label' => 'Oferecer boleto do Banco do Brasil no pagamento', 'default' => 'no'),
                'ambiente' => array('title' => 'Ambiente', 'type' => 'select', 'default' => 'simulacao',
                    'options' => array('simulacao' => 'Simulação (só a gestão vê; sem valor bancário)', 'homologacao' => 'Homologação BB (testes do banco)', 'producao' => 'Produção (boletos reais)')),
                'title' => array('title' => 'Nome no checkout', 'type' => 'text', 'default' => 'Boleto Banco do Brasil (com Pix)'),
                'description' => array('title' => 'Descrição no checkout', 'type' => 'textarea', 'default' => 'O boleto é gerado na hora e também pode ser pago por Pix. O acesso ao curso é liberado automaticamente após a confirmação do pagamento.'),
                'sec_conv' => array('title' => 'Convênio de cobrança', 'type' => 'title'),
                'convenio' => array('title' => 'Número do convênio', 'type' => 'text', 'description' => '7 dígitos, informado pelo gerente BB.'),
                'carteira' => array('title' => 'Carteira', 'type' => 'text', 'default' => '17'),
                'variacao' => array('title' => 'Variação da carteira', 'type' => 'text', 'default' => '35'),
                'tipo_titulo' => array('title' => 'Tipo do título', 'type' => 'select', 'default' => '2', 'options' => array('2' => 'DM – Duplicata mercantil', '4' => 'DS – Duplicata de serviço', '99' => 'Outros')),
                'sec_regras' => array('title' => 'Regras do boleto', 'type' => 'title'),
                'dias_vencimento' => array('title' => 'Vencimento (dias após o pedido)', 'type' => 'number', 'default' => '3'),
                'dias_apos_venc' => array('title' => 'Aceitar pagamento até (dias após o vencimento)', 'type' => 'number', 'default' => '5', 'description' => 'Depois disso o boleto é baixado e o pedido cancelado.'),
                'multa' => array('title' => 'Multa após o vencimento (%)', 'type' => 'text', 'default' => '2'),
                'juros' => array('title' => 'Juros de mora (% ao mês)', 'type' => 'text', 'default' => '1'),
                'pix' => array('title' => 'Pix no boleto', 'type' => 'checkbox', 'label' => 'Gerar QR Code Pix junto com o boleto (o convênio precisa ter Pix habilitado)', 'default' => 'yes'),
                'mensagem' => array('title' => 'Mensagem no boleto', 'type' => 'text', 'default' => 'Pagamento de curso - IEP Sistema de Ensino'),
                'cep_padrao' => array('title' => 'CEP padrão do pagador', 'type' => 'text', 'default' => '15700000', 'description' => 'Usado quando o aluno não informou endereço. Cidade e UF abaixo idem.'),
                'cidade_padrao' => array('title' => 'Cidade padrão', 'type' => 'text', 'default' => 'Jales'),
                'uf_padrao' => array('title' => 'UF padrão', 'type' => 'text', 'default' => 'SP'),
                'sec_cred' => array('title' => 'Credenciais – Portal Developers BB', 'type' => 'title', 'description' => 'Aplicação com a API Cobranças habilitada. Escopos: cobrancas.boletos-requisicao e cobrancas.boletos-info.'),
                'client_id' => array('title' => 'Client ID', 'type' => 'text'),
                'client_secret' => array('title' => 'Client Secret', 'type' => 'password'),
                'app_key' => array('title' => 'Developer Application Key (gw-dev-app-key)', 'type' => 'text'),
                'mtls_cert' => array('title' => 'Certificado mTLS (caminho no servidor, opcional)', 'type' => 'text', 'description' => 'Só se o BB exigir certificado de cliente: caminho do arquivo .pem fora da pasta pública.'),
                'mtls_key' => array('title' => 'Chave do certificado mTLS (caminho, opcional)', 'type' => 'text'),
                'sec_urls' => array('title' => 'Endereços da API (altere só se o BB mudar)', 'type' => 'title'),
                'url_oauth_hm' => array('title' => 'OAuth – homologação', 'type' => 'text', 'default' => 'https://oauth.hm.bb.com.br/oauth/token'),
                'url_api_hm' => array('title' => 'API – homologação', 'type' => 'text', 'default' => 'https://api.hm.bb.com.br/cobrancas/v2'),
                'url_oauth_prod' => array('title' => 'OAuth – produção', 'type' => 'text', 'default' => 'https://oauth.bb.com.br/oauth/token'),
                'url_api_prod' => array('title' => 'API – produção', 'type' => 'text', 'default' => 'https://api.bb.com.br/cobrancas/v2'),
            );
        }

        public function is_available() {
            if (!parent::is_available() || get_woocommerce_currency() !== 'BRL') return false;
            if ($this->get_option('ambiente') === 'simulacao') return iep_bb_e_gestor();
            return (bool) ($this->get_option('client_id') && $this->get_option('client_secret') && $this->get_option('app_key') && $this->get_option('convenio'));
        }

        public function payment_fields() {
            if ($this->description) echo wpautop(wp_kses_post($this->description));
            if ($this->get_option('ambiente') === 'simulacao') echo '<p><b>Modo simulação:</b> boleto sem valor bancário, visível só para a gestão.</p>';
            if (iep_bb_pedir_doc()) {
                echo '<p class="form-row form-row-wide"><label for="iep_bb_cpf">CPF ou CNPJ de quem vai pagar <span class="required">*</span></label>'
                    . '<input id="iep_bb_cpf" name="iep_bb_cpf" type="text" inputmode="numeric" class="input-text" autocomplete="off"></p>';
            }
        }

        public function validate_fields() {
            if (iep_bb_pedir_doc() && !iep_bb_doc_valido(wp_unslash($_POST['iep_bb_cpf'] ?? ''))) {
                wc_add_notice('Informe um CPF ou CNPJ válido de quem vai pagar o boleto.', 'error');
                return false;
            }
            return true;
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            $doc = sanitize_text_field(wp_unslash($_POST['iep_bb_cpf'] ?? ''));
            $r = iep_bb_emitir($order, $doc);
            if (is_wp_error($r)) {
                wc_add_notice('Não foi possível gerar o boleto agora. ' . $r->get_error_message(), 'error');
                $order->add_order_note('Falha ao gerar boleto BB: ' . $r->get_error_message());
                return array('result' => 'failure');
            }
            $order->update_status('on-hold', 'Boleto BB gerado (' . $order->get_meta('_iep_bb_ambiente') . '), vencimento ' . wp_date('d/m/Y', strtotime($order->get_meta('_iep_bb_venc') . ' 12:00')) . '.');
            WC()->cart->empty_cart();
            return array('result' => 'success', 'redirect' => $this->get_return_url($order));
        }
    }

    add_filter('woocommerce_payment_gateways', function ($g) { $g[] = 'IEP_Gateway_Boleto_BB'; return $g; });
}, 20);

function iep_bb_pedir_doc() {
    if (!is_user_logged_in()) return true;
    list(, $doc) = iep_bb_responsavel(get_current_user_id());
    return !iep_bb_doc_valido($doc);
}

add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

/* Checkout em blocos */
add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) return;

    class IEP_Boleto_BB_Blocos extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
        protected $name = IEP_BB_ID;
        public function initialize() { $this->settings = iep_bb_cfg(); }
        public function is_active() {
            $gs = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
            return isset($gs[IEP_BB_ID]) && $gs[IEP_BB_ID]->is_available();
        }
        public function get_payment_method_script_handles() {
            wp_register_script('iep-boleto-bb-blocos', false, array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'), '1.0.0', true);
            wp_add_inline_script('iep-boleto-bb-blocos', iep_bb_js_blocos());
            return array('iep-boleto-bb-blocos');
        }
        public function get_payment_method_data() {
            return array(
                'title' => iep_bb_cfg('title', 'Boleto Banco do Brasil (com Pix)'),
                'description' => iep_bb_cfg('description') . (iep_bb_ambiente() === 'simulacao' ? ' [Modo simulação: sem valor bancário]' : ''),
                'pedir_doc' => iep_bb_pedir_doc(),
                'supports' => array('products'),
            );
        }
    }
    add_action('woocommerce_blocks_payment_method_type_registration', function ($reg) { $reg->register(new IEP_Boleto_BB_Blocos()); });
});

function iep_bb_js_blocos() {
    return <<<'JS'
(function(){
  var s = window.wc.wcSettings.getSetting('iep_boleto_bb_data', {});
  var el = window.wp.element.createElement, useState = window.wp.element.useState, useEffect = window.wp.element.useEffect;
  var titulo = window.wp.htmlEntities.decodeEntities(s.title || 'Boleto Banco do Brasil');
  function Conteudo(props){
    var e = useState(''), doc = e[0], setDoc = e[1];
    var tipos = props.emitResponse.responseTypes;
    useEffect(function(){
      return props.eventRegistration.onPaymentSetup(function(){
        if (!s.pedir_doc) return {type: tipos.SUCCESS};
        var d = doc.replace(/\D/g, '');
        if (d.length !== 11 && d.length !== 14) return {type: tipos.ERROR, message: 'Informe o CPF ou CNPJ de quem vai pagar o boleto.'};
        return {type: tipos.SUCCESS, meta: {paymentMethodData: {iep_bb_cpf: d}}};
      });
    }, [doc]);
    return el('div', null,
      el('p', null, window.wp.htmlEntities.decodeEntities(s.description || '')),
      s.pedir_doc ? el('label', {style: {display: 'block', fontWeight: 600}}, 'CPF ou CNPJ de quem vai pagar',
        el('input', {type: 'text', inputMode: 'numeric', value: doc, autoComplete: 'off',
          onChange: function(ev){ setDoc(ev.target.value); },
          style: {display: 'block', width: '100%', padding: '10px', marginTop: '6px', border: '1.5px solid #1d4ed8', borderRadius: '8px'}})) : null);
  }
  window.wc.wcBlocksRegistry.registerPaymentMethod({
    name: 'iep_boleto_bb', label: el('span', null, titulo), ariaLabel: titulo,
    content: el(Conteudo), edit: el(Conteudo), canMakePayment: function(){ return true; },
    supports: {features: s.supports || ['products']}
  });
})();
JS;
}

/* =========================================================
 * Exibição para o aluno: obrigado, pedido, e-mail, impressão
 * ======================================================= */

function iep_bb_url_imprimir($order) {
    return add_query_arg(array('iep_boleto' => $order->get_id(), 'k' => $order->get_order_key()), home_url('/'));
}

function iep_bb_resumo_html($order, $email = false) {
    if (!$order || $order->get_payment_method() !== IEP_BB_ID || !$order->get_meta('_iep_bb_linha')) return '';
    $linha = iep_bb_formatar_linha($order->get_meta('_iep_bb_linha'));
    $pix = $order->get_meta('_iep_bb_pix');
    $venc = wp_date('d/m/Y', strtotime($order->get_meta('_iep_bb_venc') . ' 12:00'));
    $pago = $order->is_paid();
    $sim = $order->get_meta('_iep_bb_ambiente') === 'simulacao';
    $box = 'margin:20px 0;padding:18px 20px;border:1.5px solid #1d4ed8;border-radius:12px;background:#f5f8ff;font-family:Inter,system-ui,sans-serif;color:#0f172a';
    $h = '<div style="' . $box . '">';
    if ($pago) return $h . '<b>Boleto pago. Obrigado!</b></div>';
    $h .= '<div style="font-size:17px;font-weight:700;margin-bottom:6px">Boleto Banco do Brasil' . ($sim ? ' <span style="color:#b45309">(SIMULAÇÃO – sem valor)</span>' : '') . '</div>';
    $h .= '<div>Valor: <b>R$ ' . number_format((float) $order->get_meta('_iep_bb_valor'), 2, ',', '.') . '</b> · Vencimento: <b>' . $venc . '</b></div>';
    $h .= '<div style="margin-top:12px;font-size:13px;color:#475569">Linha digitável</div>';
    $h .= '<div style="font-family:Consolas,monospace;font-size:16px;font-weight:700;word-break:break-all" id="iep-bb-linha">' . esc_html($linha) . '</div>';
    if (!$email) $h .= '<button type="button" onclick="navigator.clipboard.writeText(\'' . esc_js(preg_replace('/\D/', '', $linha)) . '\');this.textContent=\'Copiado!\'" style="margin-top:8px;padding:8px 14px;border:1.5px solid #1d4ed8;border-radius:8px;background:#fff;color:#1d4ed8;font-weight:600;cursor:pointer">Copiar linha digitável</button> ';
    $h .= ' <a href="' . esc_url(iep_bb_url_imprimir($order)) . '" target="_blank" style="display:inline-block;margin-top:8px;padding:8px 14px;border-radius:8px;background:#1d4ed8;color:#fff;font-weight:600;text-decoration:none">Imprimir boleto</a>';
    if ($pix) {
        $h .= '<div style="margin-top:14px;font-size:13px;color:#475569">Pix copia e cola (pagamento confirmado em minutos)</div>';
        $h .= '<textarea readonly style="width:100%;min-height:70px;font-family:Consolas,monospace;font-size:12px;border:1px solid #cbd5e1;border-radius:8px;padding:8px">' . esc_textarea($pix) . '</textarea>';
        if (!$email) $h .= '<button type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent=\'Copiado!\'" style="margin-top:6px;padding:8px 14px;border:1.5px solid #1d4ed8;border-radius:8px;background:#fff;color:#1d4ed8;font-weight:600;cursor:pointer">Copiar código Pix</button>';
    }
    $h .= '<p style="margin:12px 0 0;font-size:13px;color:#475569">Assim que o banco confirmar o pagamento, o acesso ao curso é liberado automaticamente. Pelo Pix leva poucos minutos; pelo código de barras, até 3 dias úteis.</p>';
    return $h . '</div>';
}

add_action('woocommerce_thankyou_' . IEP_BB_ID, function ($order_id) { echo iep_bb_resumo_html(wc_get_order($order_id)); }, 1);
add_action('woocommerce_order_details_before_order_table', function ($order) {
    if (!is_wc_endpoint_url('order-received')) echo iep_bb_resumo_html($order);
});
add_action('woocommerce_email_before_order_table', function ($order, $admin) {
    if (!$admin && $order->has_status('on-hold')) echo iep_bb_resumo_html($order, true);
}, 5, 2);

add_action('template_redirect', function () {
    if (empty($_GET['iep_boleto'])) return;
    $o = wc_get_order(absint($_GET['iep_boleto']));
    if (!$o || !hash_equals($o->get_order_key(), (string) ($_GET['k'] ?? '')) || !$o->get_meta('_iep_bb_linha')) wp_die('Boleto não encontrado.', 'Boleto', array('response' => 404));
    nocache_headers();
    header('X-Robots-Tag: noindex');
    echo iep_bb_ficha_html($o);
    exit;
});

function iep_bb_ficha_html($o) {
    $sim = $o->get_meta('_iep_bb_ambiente') === 'simulacao';
    $linha = iep_bb_formatar_linha($o->get_meta('_iep_bb_linha'));
    $barras = $o->get_meta('_iep_bb_barras') ?: iep_bb_linha_para_barras($o->get_meta('_iep_bb_linha'));
    $venc = wp_date('d/m/Y', strtotime($o->get_meta('_iep_bb_venc') . ' 12:00'));
    $valor = 'R$ ' . number_format((float) $o->get_meta('_iep_bb_valor'), 2, ',', '.');
    $benef = esc_html(iep_bb_cfg('beneficiario', get_bloginfo('name')));
    $nosso = esc_html(substr((string) $o->get_meta('_iep_bb_numero'), 3));
    $pag = esc_html($o->get_meta('_iep_bb_pagador'));
    $multa = (float) iep_bb_cfg('multa', 2); $juros = (float) iep_bb_cfg('juros', 1);
    $instr = esc_html(iep_bb_cfg('mensagem', '')) . '<br>Após o vencimento: multa de ' . number_format($multa, 2, ',', '.') . '% e juros de ' . number_format($juros, 2, ',', '.') . '% ao mês.<br>Não receber após ' . max(1, (int) iep_bb_cfg('dias_apos_venc', 5)) . ' dias do vencimento.';
    $cel = function ($rot, $val, $estilo = '') { return '<td style="' . $estilo . '"><small>' . $rot . '</small><div>' . $val . '</div></td>'; };
    $h = '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Boleto – Pedido ' . $o->get_id() . '</title><style>'
        . 'body{font-family:Arial,Helvetica,sans-serif;color:#000;margin:24px auto;max-width:720px;font-size:12px}'
        . 'table{width:100%;border-collapse:collapse}td{border:1px solid #000;padding:3px 5px;vertical-align:top}small{display:block;font-size:9px;color:#333}'
        . 'td div{font-size:12px;font-weight:bold;min-height:14px}.topo td{border:0;border-bottom:2px solid #000;font-size:18px;font-weight:bold;padding:4px 6px}'
        . '.bb-barras{display:flex;height:50px;margin:10px 0 0}.bb-barras span{display:block;height:50px}.sim{border:2px dashed #b45309;color:#b45309;padding:6px;text-align:center;font-weight:bold;margin-bottom:10px}'
        . '.corte{border-top:1px dashed #000;margin:18px 0}.acoes{text-align:right;margin-bottom:12px}@media print{.acoes{display:none}}</style></head><body>';
    $h .= '<div class="acoes"><button onclick="window.print()">Imprimir</button></div>';
    if ($sim) $h .= '<div class="sim">SIMULAÇÃO – ESTE BOLETO NÃO TEM VALOR BANCÁRIO</div>';
    $h .= '<table><tr>' . $cel('Beneficiário', $benef) . $cel('Vencimento', $venc) . $cel('Valor', $valor) . '</tr><tr>'
        . $cel('Pagador', $pag) . $cel('Nosso número', $nosso) . $cel('Pedido', '#' . $o->get_id()) . '</tr></table><div class="corte"></div>';
    $h .= '<table class="topo"><tr><td style="width:120px">Banco do Brasil</td><td style="width:70px;border-left:2px solid #000">001-9</td><td style="text-align:right;border-left:2px solid #000">' . esc_html($linha) . '</td></tr></table>';
    $h .= '<table><tr>' . $cel('Local de pagamento', 'Pagável em qualquer banco até o vencimento. Após, somente no Banco do Brasil.', 'width:75%') . $cel('Vencimento', $venc) . '</tr>'
        . '<tr>' . $cel('Beneficiário', $benef) . $cel('Convênio', esc_html($o->get_meta('_iep_bb_convenio'))) . '</tr>'
        . '<tr>' . $cel('Data do documento', wp_date('d/m/Y', $o->get_date_created() ? $o->get_date_created()->getTimestamp() : time())) . $cel('Nosso número', $nosso) . '</tr>'
        . '<tr>' . $cel('Instruções (texto de responsabilidade do beneficiário)', $instr) . $cel('(=) Valor do documento', $valor) . '</tr>'
        . '<tr><td colspan="2"><small>Pagador</small><div>' . $pag . '</div></td></tr></table>';
    $h .= iep_bb_barras_html($barras) . '<div style="font-size:9px;margin-top:4px">Autenticação mecânica – Ficha de compensação</div>';
    return $h . '</body></html>';
}

/* =========================================================
 * Administração do pedido
 * ======================================================= */

add_action('add_meta_boxes', function () {
    $tela = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
    add_meta_box('iep-bb', 'Boleto Banco do Brasil', function ($obj) {
        $o = $obj instanceof WC_Order ? $obj : wc_get_order($obj->ID);
        if (!$o || $o->get_payment_method() !== IEP_BB_ID) { echo '<p>Pedido sem boleto BB.</p>'; return; }
        echo '<p><b>Ambiente:</b> ' . esc_html($o->get_meta('_iep_bb_ambiente')) . '<br><b>Nosso número:</b> ' . esc_html($o->get_meta('_iep_bb_numero'))
            . '<br><b>Vencimento:</b> ' . esc_html($o->get_meta('_iep_bb_venc')) . '<br><b>Pagador:</b> ' . esc_html($o->get_meta('_iep_bb_pagador'))
            . '<br><b>Última consulta:</b> ' . esc_html($o->get_meta('_iep_bb_consultado') ?: '—') . '</p>';
        if ($o->get_meta('_iep_bb_linha')) echo '<p><a target="_blank" href="' . esc_url(iep_bb_url_imprimir($o)) . '">Ver boleto</a></p>';
        if (!$o->is_paid()) {
            $u = function ($acao) use ($o) { return wp_nonce_url(admin_url('admin-post.php?action=' . $acao . '&pedido=' . $o->get_id()), $acao . $o->get_id()); };
            if ($o->get_meta('_iep_bb_ambiente') === 'simulacao') echo '<p><a class="button" href="' . esc_url($u('iep_bb_simular')) . '">Simular pagamento</a></p>';
            else echo '<p><a class="button" href="' . esc_url($u('iep_bb_consultar')) . '">Consultar pagamento no BB agora</a></p>';
        }
    }, $tela, 'side', 'high');
});

foreach (array('iep_bb_consultar', 'iep_bb_simular') as $acao) {
    add_action('admin_post_' . $acao, function () use ($acao) {
        $id = absint($_GET['pedido'] ?? 0);
        if (!current_user_can('edit_shop_orders') || !wp_verify_nonce($_GET['_wpnonce'] ?? '', $acao . $id)) wp_die('Sem permissão.');
        $o = wc_get_order($id);
        if ($o) {
            if ($acao === 'iep_bb_simular' && $o->get_meta('_iep_bb_ambiente') === 'simulacao' && !$o->is_paid()) {
                $o->add_order_note('Pagamento SIMULADO por ' . wp_get_current_user()->display_name . ' (boleto sem valor bancário).');
                $o->payment_complete('SIMULACAO-' . $o->get_meta('_iep_bb_numero'));
            } elseif ($acao === 'iep_bb_consultar') {
                $o->add_order_note('Consulta manual ao BB: ' . iep_bb_verificar($o));
            }
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    });
}
