<?php
/**
 * Plugin Name: IEP Grade Curricular
 * Description: Cadastro de grades curriculares por curso (módulos, componentes curriculares, aulas, carga horária, estágio e apuração de nota), cadastro de disciplinas, busca completa, navegação, cópia e impressão. Alunos consultam a grade dos seus cursos. Requer IEP App.
 * Version: 1.0.0
 * Author: IEP Sistema de Ensino
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

define('IEP_GC_DB', '1');

function iep_gc_t($n) { global $wpdb; return $wpdb->prefix . 'iep_gc_' . $n; }

/* =========================================================
 * Tabelas
 * ======================================================= */

function iep_gc_instalar() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE " . iep_gc_t('disciplinas') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        codigo VARCHAR(20) NOT NULL DEFAULT '',
        nome VARCHAR(200) NOT NULL,
        area VARCHAR(120) NOT NULL DEFAULT '',
        ementa TEXT NULL,
        ativo TINYINT(1) NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY codigo (codigo),
        KEY nome (nome(60))
    ) $c;");
    dbDelta("CREATE TABLE " . iep_gc_t('grades') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        numero INT UNSIGNED NOT NULL DEFAULT 0,
        descricao VARCHAR(200) NOT NULL,
        curso_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        curso_nome VARCHAR(200) NOT NULL DEFAULT '',
        unidade_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        periodo VARCHAR(20) NOT NULL DEFAULT 'noturno',
        modulos TINYINT UNSIGNED NOT NULL DEFAULT 4,
        fundamento TEXT NULL,
        publicada TINYINT(1) NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL,
        atualizado_em DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY numero (numero),
        KEY curso (curso_id)
    ) $c;");
    dbDelta("CREATE TABLE " . iep_gc_t('modulos') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        grade_id BIGINT UNSIGNED NOT NULL,
        modulo TINYINT UNSIGNED NOT NULL,
        semanas SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        dias SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        duracao_aula SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY grade_modulo (grade_id, modulo)
    ) $c;");
    dbDelta("CREATE TABLE " . iep_gc_t('itens') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        grade_id BIGINT UNSIGNED NOT NULL,
        modulo TINYINT UNSIGNED NOT NULL DEFAULT 1,
        seq SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        disciplina_id BIGINT UNSIGNED NOT NULL,
        aulas SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        carga DECIMAL(7,1) NOT NULL DEFAULT 0,
        estagio DECIMAL(7,1) NOT NULL DEFAULT 0,
        apura_nota TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY  (id),
        KEY grade (grade_id, modulo, seq),
        KEY disciplina (disciplina_id)
    ) $c;");
    update_option('iep_gc_db', IEP_GC_DB, false);
}
register_activation_hook(__FILE__, 'iep_gc_instalar');
add_action('plugins_loaded', function () { if (get_option('iep_gc_db') !== IEP_GC_DB) iep_gc_instalar(); });

/* =========================================================
 * Consultas
 * ======================================================= */

function iep_gc_periodos() { return array('diurno' => 'Diurno', 'noturno' => 'Noturno', 'integral' => 'Integral', 'ead' => 'EAD (on-line)'); }

function iep_gc_grade($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . iep_gc_t('grades') . " WHERE id=%d", $id));
}

function iep_gc_curso_rotulo($g) {
    if ($g->curso_id && function_exists('iep_curso') && ($c = iep_curso($g->curso_id))) return $c->titulo;
    return $g->curso_nome !== '' ? $g->curso_nome : '—';
}

function iep_gc_unidade_rotulo($id) {
    if (!$id) return 'Todas as unidades';
    return function_exists('iep_un') && ($u = iep_un($id)) ? $u->nome : '—';
}

function iep_gc_modulo($grade_id, $m) {
    global $wpdb;
    $r = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . iep_gc_t('modulos') . " WHERE grade_id=%d AND modulo=%d", $grade_id, $m));
    return $r ? $r : (object) array('semanas' => 0, 'dias' => 0, 'duracao_aula' => 0);
}

function iep_gc_itens($grade_id, $m = 0) {
    global $wpdb;
    $sql = "SELECT i.*, d.codigo, d.nome FROM " . iep_gc_t('itens') . " i JOIN " . iep_gc_t('disciplinas') . " d ON d.id=i.disciplina_id WHERE i.grade_id=%d";
    $args = array($grade_id);
    if ($m) { $sql .= " AND i.modulo=%d"; $args[] = $m; }
    return $wpdb->get_results($wpdb->prepare($sql . " ORDER BY i.modulo, i.seq, d.nome", $args));
}

function iep_gc_totais($itens) {
    $t = array('aulas' => 0, 'carga' => 0, 'estagio' => 0, 'n' => count($itens));
    foreach ($itens as $i) { $t['aulas'] += (int) $i->aulas; $t['carga'] += (float) $i->carga; $t['estagio'] += (float) $i->estagio; }
    return $t;
}

function iep_gc_h($v) { $v = (float) $v; return ($v == (int) $v ? number_format($v, 0, ',', '.') : number_format($v, 1, ',', '.')) . ' h'; }

/** Busca completa: texto (número, descrição, curso, disciplina, código), curso, período, unidade. */
function iep_gc_buscar($f, $so_publicadas = false, $pagina = 1, $por = 20) {
    global $wpdb;
    $tg = iep_gc_t('grades'); $ti = iep_gc_t('itens'); $td = iep_gc_t('disciplinas'); $tc = $wpdb->prefix . 'iep_cursos';
    $tem_cursos = $wpdb->get_var("SHOW TABLES LIKE '" . esc_sql($tc) . "'") === $tc;
    $w = array('1=1'); $a = array();
    if ($so_publicadas) $w[] = 'g.publicada=1';
    if (!empty($f['q'])) {
        $like = '%' . $wpdb->esc_like($f['q']) . '%';
        $cond = array('g.descricao LIKE %s', 'g.curso_nome LIKE %s', 'g.fundamento LIKE %s',
            "EXISTS (SELECT 1 FROM $ti i JOIN $td d ON d.id=i.disciplina_id WHERE i.grade_id=g.id AND (d.nome LIKE %s OR d.codigo LIKE %s))");
        array_push($a, $like, $like, $like, $like, $like);
        if ($tem_cursos) { $cond[] = "EXISTS (SELECT 1 FROM $tc c WHERE c.id=g.curso_id AND c.titulo LIKE %s)"; $a[] = $like; }
        if (ctype_digit((string) $f['q'])) { $cond[] = 'g.numero=%d'; $a[] = (int) $f['q']; }
        $w[] = '(' . implode(' OR ', $cond) . ')';
    }
    if (!empty($f['curso'])) { $w[] = 'g.curso_id=%d'; $a[] = (int) $f['curso']; }
    if (!empty($f['periodo']) && isset(iep_gc_periodos()[$f['periodo']])) { $w[] = 'g.periodo=%s'; $a[] = $f['periodo']; }
    if (!empty($f['unidade'])) { $w[] = '(g.unidade_id=%d OR g.unidade_id=0)'; $a[] = (int) $f['unidade']; }
    if (!empty($f['disciplina'])) { $w[] = "EXISTS (SELECT 1 FROM $ti i WHERE i.grade_id=g.id AND i.disciplina_id=%d)"; $a[] = (int) $f['disciplina']; }
    $ordem = array('numero' => 'g.numero', 'descricao' => 'g.descricao', 'atualizado' => 'g.atualizado_em DESC');
    $ord = isset($ordem[$f['ordem'] ?? '']) ? $ordem[$f['ordem']] : 'g.descricao';
    $where = implode(' AND ', $w);
    $total = (int) $wpdb->get_var($a ? $wpdb->prepare("SELECT COUNT(*) FROM $tg g WHERE $where", $a) : "SELECT COUNT(*) FROM $tg g WHERE $where");
    $off = max(0, ($pagina - 1) * $por);
    $sql = "SELECT g.*, (SELECT COUNT(*) FROM $ti i WHERE i.grade_id=g.id) componentes, (SELECT COALESCE(SUM(carga),0) FROM $ti i WHERE i.grade_id=g.id) carga_total
            FROM $tg g WHERE $where ORDER BY $ord LIMIT %d OFFSET %d";
    $lista = $wpdb->get_results($wpdb->prepare($sql, array_merge($a, array($por, $off))));
    return array($lista, $total);
}

/** Grades dos cursos do aluno (matrícula em curso ou turma ligada a curso). */
function iep_gc_do_aluno($uid) {
    global $wpdb;
    $ids = array();
    $tm = $wpdb->prefix . 'iep_matriculas';
    if ($wpdb->get_var("SHOW TABLES LIKE '" . esc_sql($tm) . "'") === $tm) {
        $ids = array_merge($ids, $wpdb->get_col($wpdb->prepare("SELECT curso_id FROM $tm WHERE aluno_id=%d AND status IN ('ativa','concluida','pendente')", $uid)));
    }
    if (function_exists('iep_tabela')) {
        $ids = array_merge($ids, $wpdb->get_col($wpdb->prepare("SELECT t.curso_id FROM " . iep_tabela('turma_alunos') . " ta JOIN " . iep_tabela('turmas') . " t ON t.id=ta.turma_id WHERE ta.aluno_id=%d AND t.curso_id>0", $uid)));
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $extra = array_filter(array_map('intval', explode(',', (string) get_user_meta($uid, 'iep_gc_grades', true))));
    $w = array();
    if ($ids) $w[] = 'curso_id IN (' . implode(',', $ids) . ')';
    if ($extra) $w[] = 'id IN (' . implode(',', $extra) . ')';
    if (!$w) return array();
    $un = function_exists('iep_un_do_aluno') ? iep_un_do_aluno($uid) : 0;
    return $wpdb->get_results("SELECT * FROM " . iep_gc_t('grades') . " WHERE publicada=1 AND (" . implode(' OR ', $w) . ")" . ($un ? " AND (unidade_id=0 OR unidade_id=" . (int) $un . ")" : '') . " ORDER BY descricao");
}

function iep_gc_proximo_numero() {
    global $wpdb;
    return (int) $wpdb->get_var("SELECT COALESCE(MAX(numero),0)+1 FROM " . iep_gc_t('grades'));
}

function iep_gc_disciplina_resolver($texto, $criar = true) {
    global $wpdb;
    $texto = trim((string) $texto);
    if ($texto === '') return 0;
    $td = iep_gc_t('disciplinas');
    if (preg_match('/^\s*([A-Za-z0-9.\-]+)\s+[–-]\s+(.+)$/u', $texto, $m)) {
        $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $td WHERE codigo=%s AND nome=%s LIMIT 1", $m[1], trim($m[2])));
        if ($id) return $id;
    }
    $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $td WHERE codigo=%s OR nome=%s ORDER BY (codigo=%s) DESC LIMIT 1", $texto, $texto, $texto));
    if ($id || !$criar) return $id;
    $wpdb->insert($td, array('codigo' => iep_gc_codigo_novo(), 'nome' => mb_substr($texto, 0, 200), 'criado_em' => current_time('mysql')));
    return (int) $wpdb->insert_id;
}

function iep_gc_codigo_novo() {
    global $wpdb;
    $n = (int) $wpdb->get_var("SELECT COALESCE(MAX(CAST(codigo AS UNSIGNED)),0)+1 FROM " . iep_gc_t('disciplinas') . " WHERE codigo REGEXP '^[0-9]+$'");
    return str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/* =========================================================
 * Integração com o /app: menu, permissões, telas
 * ======================================================= */

function iep_gc_gestor() { return current_user_can('iep_gerir_escola'); }

add_filter('iep_app_menu', function ($m, $perfis) {
    if (in_array('gestor', $perfis, true)) {
        foreach ($m as $i => $it) {
            if (count($it) === 1 && $it[0] === 'Acadêmico') {
                array_splice($m, $i + 1, 0, array(array('grades', 'Grades curriculares', 'cursos'), array('disciplinas', 'Disciplinas', 'cursos')));
                return $m;
            }
        }
        $m[] = array('Acadêmico'); $m[] = array('grades', 'Grades curriculares', 'cursos'); $m[] = array('disciplinas', 'Disciplinas', 'cursos');
    } elseif (in_array('professor', $perfis, true)) {
        $m[] = array('grades', 'Grades curriculares', 'cursos');
    } elseif (in_array('aluno', $perfis, true) && !in_array('responsavel', $perfis, true)) {
        $m[] = array('minha-grade', 'Grade curricular', 'cursos');
    }
    if (in_array('responsavel', $perfis, true) && !in_array('gestor', $perfis, true) && !in_array('professor', $perfis, true)) $m[] = array('minha-grade', 'Grade curricular', 'cursos');
    return $m;
}, 30, 2);

add_filter('iep_app_views_permitidas', function ($mapa, $perfis) {
    $g = in_array('gestor', $perfis, true); $p = in_array('professor', $perfis, true);
    $mapa['grades'] = $g || $p;
    $mapa['grade'] = $g || $p;
    $mapa['disciplinas'] = $g;
    $mapa['minha-grade'] = true;
    $mapa['grade-imprimir'] = true;
    return $mapa;
}, 10, 2);

add_filter('iep_app_view_html', function ($html, $view, $perfis, $u) {
    switch ($view) {
        case 'grades': return iep_gc_view_lista(false);
        case 'grade': return iep_gc_view_grade($u);
        case 'disciplinas': return iep_gc_view_disciplinas();
        case 'minha-grade': return iep_gc_view_aluno($u);
    }
    return $html;
}, 10, 4);

add_filter('iep_app_css_extra', function ($css) { return $css . iep_gc_css(); });

/* Impressão: página limpa, sem o menu do /app */
add_action('template_redirect', function () {
    if (!is_page('app') || ($_GET['v'] ?? '') !== 'grade-imprimir' || !is_user_logged_in()) return;
    $g = iep_gc_grade(absint($_GET['id'] ?? 0));
    if (!$g) return;
    $u = wp_get_current_user();
    $pode = iep_gc_gestor() || current_user_can('iep_fazer_chamada') || ($g->publicada && in_array((int) $g->id, array_map(function ($x) { return (int) $x->id; }, iep_gc_do_aluno_ou_filhos($u->ID)), true));
    if (!$pode) return;
    nocache_headers();
    echo iep_gc_html_impressao($g); // phpcs:ignore
    exit;
}, 0);

function iep_gc_do_aluno_ou_filhos($uid) {
    $r = iep_gc_do_aluno($uid);
    if (function_exists('iep_tabela')) {
        global $wpdb;
        foreach ($wpdb->get_col($wpdb->prepare("SELECT aluno_id FROM " . iep_tabela('vinculos') . " WHERE responsavel_id=%d", $uid)) as $f) $r = array_merge($r, iep_gc_do_aluno((int) $f));
    }
    $u = array();
    foreach ($r as $g) $u[$g->id] = $g;
    return array_values($u);
}

/* =========================================================
 * Gravações (POST com nonce)
 * ======================================================= */

add_action('template_redirect', function () {
    if (!is_page('app') || !is_user_logged_in() || empty($_POST['iep_gc'])) return;
    if (!iep_gc_gestor() || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_iepgc'] ?? '')), 'iep_gc')) { wp_safe_redirect(iep_app_url('grades')); exit; }
    global $wpdb;
    $acao = sanitize_key($_POST['iep_gc']);
    $p = function ($k) { return isset($_POST[$k]) ? sanitize_text_field(wp_unslash($_POST[$k])) : ''; };
    $num = function ($k) use ($p) { return (float) str_replace(',', '.', preg_replace('/[^\d,.]/', '', $p($k))); };
    $tg = iep_gc_t('grades'); $ti = iep_gc_t('itens'); $agora = current_time('mysql');
    $id = absint($p('id')); $mod = max(1, absint($p('modulo')));

    switch ($acao) {
        case 'salvar_grade':
            $d = array(
                'descricao' => $p('descricao'), 'curso_id' => absint($p('curso_id')), 'curso_nome' => $p('curso_nome'),
                'unidade_id' => absint($p('unidade_id')), 'periodo' => isset(iep_gc_periodos()[$p('periodo')]) ? $p('periodo') : 'noturno',
                'modulos' => min(12, max(1, absint($p('modulos')) ?: 4)),
                'fundamento' => sanitize_textarea_field(wp_unslash($_POST['fundamento'] ?? '')),
                'publicada' => $p('publicada') === '0' ? 0 : 1, 'atualizado_em' => $agora,
            );
            if ($d['descricao'] === '') { wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'erro' => 'descricao'))); exit; }
            if ($d['curso_id']) $d['curso_nome'] = '';
            if ($id) $wpdb->update($tg, $d, array('id' => $id));
            else { $d['numero'] = iep_gc_proximo_numero(); $d['criado_em'] = $agora; $wpdb->insert($tg, $d); $id = (int) $wpdb->insert_id; }
            $wpdb->replace(iep_gc_t('modulos'), array('grade_id' => $id, 'modulo' => $mod, 'semanas' => absint($p('semanas')), 'dias' => absint($p('dias')), 'duracao_aula' => absint($p('duracao_aula'))));
            wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'm' => $mod, 'ok' => 'grade'))); exit;

        case 'item':
            if (!iep_gc_grade($id)) break;
            $disc = iep_gc_disciplina_resolver($p('disciplina'));
            if (!$disc) { wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'm' => $mod, 'erro' => 'disciplina'))); exit; }
            $item = absint($p('item_id'));
            $seq = absint($p('seq'));
            if (!$seq) $seq = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(seq),0)+1 FROM $ti WHERE grade_id=%d AND modulo=%d", $id, $mod));
            $d = array('grade_id' => $id, 'modulo' => $mod, 'seq' => $seq, 'disciplina_id' => $disc, 'aulas' => absint($p('aulas')),
                       'carga' => $num('carga'), 'estagio' => $num('estagio'), 'apura_nota' => $p('apura_nota') === '0' ? 0 : 1);
            if ($item) $wpdb->update($ti, $d, array('id' => $item, 'grade_id' => $id));
            else $wpdb->insert($ti, $d);
            $wpdb->update($tg, array('atualizado_em' => $agora), array('id' => $id));
            wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'm' => $mod, 'ok' => 'item')) . '#componentes'); exit;

        case 'item_excluir':
            $wpdb->delete($ti, array('id' => absint($p('item_id')), 'grade_id' => $id));
            wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'm' => $mod, 'ok' => 'excluido')) . '#componentes'); exit;

        case 'copiar':
            $g = iep_gc_grade($id);
            if (!$g) break;
            $n = (array) $g; unset($n['id']);
            $n['numero'] = iep_gc_proximo_numero(); $n['descricao'] = mb_substr($g->descricao . ' (cópia)', 0, 200);
            $n['criado_em'] = $agora; $n['atualizado_em'] = $agora; $n['publicada'] = 0;
            $wpdb->insert($tg, $n); $novo = (int) $wpdb->insert_id;
            foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM " . iep_gc_t('modulos') . " WHERE grade_id=%d", $id), ARRAY_A) as $r) { unset($r['id']); $r['grade_id'] = $novo; $wpdb->insert(iep_gc_t('modulos'), $r); }
            foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM $ti WHERE grade_id=%d", $id), ARRAY_A) as $r) { unset($r['id']); $r['grade_id'] = $novo; $wpdb->insert($ti, $r); }
            wp_safe_redirect(iep_app_url('grade', array('id' => $novo, 'ok' => 'copia'))); exit;

        case 'excluir':
            if ($p('confirmar') === 'EXCLUIR') {
                $wpdb->delete($ti, array('grade_id' => $id));
                $wpdb->delete(iep_gc_t('modulos'), array('grade_id' => $id));
                $wpdb->delete($tg, array('id' => $id));
                wp_safe_redirect(iep_app_url('grades', array('ok' => 'excluida'))); exit;
            }
            wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'erro' => 'confirmar'))); exit;

        case 'disciplina':
            $td = iep_gc_t('disciplinas'); $did = absint($p('disc_id'));
            $d = array('codigo' => $p('codigo') !== '' ? mb_substr($p('codigo'), 0, 20) : ($did ? '' : iep_gc_codigo_novo()), 'nome' => $p('nome'), 'area' => $p('area'),
                       'ementa' => sanitize_textarea_field(wp_unslash($_POST['ementa'] ?? '')), 'ativo' => $p('ativo') === '0' ? 0 : 1);
            if ($d['codigo'] === '') unset($d['codigo']);
            if ($d['nome'] === '') { wp_safe_redirect(iep_app_url('disciplinas', array('erro' => 'nome'))); exit; }
            if ($did) $wpdb->update($td, $d, array('id' => $did));
            else { $d['criado_em'] = $agora; $wpdb->insert($td, $d); }
            wp_safe_redirect(iep_app_url('disciplinas', array('ok' => 1))); exit;

        case 'disciplina_excluir':
            $did = absint($p('disc_id'));
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $ti WHERE disciplina_id=%d", $did))) { wp_safe_redirect(iep_app_url('disciplinas', array('erro' => 'em_uso'))); exit; }
            $wpdb->delete(iep_gc_t('disciplinas'), array('id' => $did));
            wp_safe_redirect(iep_app_url('disciplinas', array('ok' => 'excluida'))); exit;

        case 'vincular_aluno':
            $aluno = absint($p('aluno_id'));
            if ($aluno && iep_gc_grade($id)) {
                $l = array_filter(array_map('intval', explode(',', (string) get_user_meta($aluno, 'iep_gc_grades', true))));
                $l[] = $id;
                update_user_meta($aluno, 'iep_gc_grades', implode(',', array_unique($l)));
            }
            wp_safe_redirect(iep_app_url('grade', array('id' => $id, 'ok' => 'aluno'))); exit;
    }
    wp_safe_redirect(iep_app_url('grades')); exit;
}, 0);

/* =========================================================
 * Telas
 * ======================================================= */

function iep_gc_form_hidden($acao, $extra = array()) {
    $h = wp_nonce_field('iep_gc', '_iepgc', false, false) . '<input type="hidden" name="iep_gc" value="' . esc_attr($acao) . '">';
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
    return $h;
}

function iep_gc_cursos_opcoes($sel = 0) {
    global $wpdb;
    $tc = $wpdb->prefix . 'iep_cursos';
    if ($wpdb->get_var("SHOW TABLES LIKE '" . esc_sql($tc) . "'") !== $tc) return '';
    $h = '';
    foreach ($wpdb->get_results("SELECT id, titulo FROM $tc ORDER BY titulo") as $c) $h .= '<option value="' . (int) $c->id . '"' . selected($sel, (int) $c->id, false) . '>' . esc_html($c->titulo) . '</option>';
    return $h;
}

function iep_gc_unidades_opcoes($sel = 0, $rotulo_todas = 'Todas as unidades') {
    $h = '<option value="0">' . esc_html($rotulo_todas) . '</option>';
    if (function_exists('iep_un_lista')) foreach (iep_un_lista() as $u) $h .= '<option value="' . (int) $u->id . '"' . selected($sel, (int) $u->id, false) . '>' . esc_html($u->nome) . '</option>';
    return $h;
}

function iep_gc_filtros_html($f, $view) {
    global $wpdb;
    $h = '<form method="get" class="card gc-busca"><input type="hidden" name="v" value="' . esc_attr($view) . '">'
        . '<label class="f gc-q"><span>Buscar</span><input type="search" name="q" value="' . esc_attr($f['q']) . '" placeholder="Número, descrição, curso, disciplina ou código" autofocus></label>'
        . '<label class="f"><span>Curso</span><select name="curso"><option value="">Selecione…</option>' . iep_gc_cursos_opcoes((int) $f['curso']) . '</select></label>'
        . '<label class="f"><span>Período</span><select name="periodo"><option value="">Selecione…</option>';
    foreach (iep_gc_periodos() as $k => $r) $h .= '<option value="' . $k . '"' . selected($f['periodo'], $k, false) . '>' . $r . '</option>';
    $h .= '</select></label>';
    if (function_exists('iep_un_lista')) $h .= '<label class="f"><span>Unidade</span><select name="unidade">' . iep_gc_unidades_opcoes((int) $f['unidade'], 'Selecione…') . '</select></label>';
    $h .= '<label class="f"><span>Disciplina</span><select name="disciplina"><option value="">Selecione…</option>';
    foreach ($wpdb->get_results("SELECT id, codigo, nome FROM " . iep_gc_t('disciplinas') . " ORDER BY nome") as $d) $h .= '<option value="' . (int) $d->id . '"' . selected((int) $f['disciplina'], (int) $d->id, false) . '>' . esc_html($d->nome . ($d->codigo ? ' (' . $d->codigo . ')' : '')) . '</option>';
    $h .= '</select></label><label class="f"><span>Ordenar por</span><select name="ordem">';
    foreach (array('descricao' => 'Descrição (A–Z)', 'numero' => 'Número', 'atualizado' => 'Atualização recente') as $k => $r) $h .= '<option value="' . $k . '"' . selected($f['ordem'], $k, false) . '>' . $r . '</option>';
    $h .= '</select></label><div class="gc-bt"><button class="btn pri">Buscar</button> <a class="btn" href="' . esc_url(iep_app_url($view)) . '">Limpar</a></div></form>';
    return $h;
}

function iep_gc_filtros_get() {
    $g = function ($k) { return isset($_GET[$k]) ? sanitize_text_field(wp_unslash($_GET[$k])) : ''; };
    return array('q' => $g('q'), 'curso' => absint($g('curso')), 'periodo' => sanitize_key($g('periodo')), 'unidade' => absint($g('unidade')),
                 'disciplina' => absint($g('disciplina')), 'ordem' => sanitize_key($g('ordem')));
}

function iep_gc_view_lista($so_publicadas) {
    $f = iep_gc_filtros_get();
    $pag = max(1, absint($_GET['pg'] ?? 1));
    list($lista, $total) = iep_gc_buscar($f, $so_publicadas, $pag);
    $ges = iep_gc_gestor();
    $acoes = $ges ? '<a class="btn pri" href="' . esc_url(iep_app_url('grade')) . '">+ Incluir grade</a>' : '';
    $h = iep_app_head('Grades curriculares', $total . ' grade(s) encontrada(s)', $acoes);
    if (($_GET['ok'] ?? '') === 'excluida') $h .= '<div class="aviso ok">Grade excluída.</div>';
    $h .= iep_gc_filtros_html($f, 'grades');
    $h .= '<div class="tbl"><table><thead><tr><th class="num">Nº</th><th>Descrição</th><th>Curso</th><th>Período</th><th>Unidade</th><th class="num">Módulos</th><th class="num">Componentes</th><th class="num">Carga total</th><th>Situação</th><th></th></tr></thead><tbody>';
    if (!$lista) $h .= '<tr><td colspan="10" class="muted">Nenhuma grade encontrada' . ($ges ? '. Clique em “Incluir grade” para cadastrar a primeira.' : '.') . '</td></tr>';
    foreach ($lista as $g) {
        $h .= '<tr><td class="num">' . (int) $g->numero . '</td><td><b>' . esc_html($g->descricao) . '</b></td><td>' . esc_html(iep_gc_curso_rotulo($g)) . '</td>'
            . '<td>' . esc_html(iep_gc_periodos()[$g->periodo] ?? $g->periodo) . '</td><td>' . esc_html(iep_gc_unidade_rotulo((int) $g->unidade_id)) . '</td>'
            . '<td class="num">' . (int) $g->modulos . '</td><td class="num">' . (int) $g->componentes . '</td><td class="num">' . iep_gc_h($g->carga_total) . '</td>'
            . '<td>' . ($g->publicada ? '<span class="tag ok">Visível aos alunos</span>' : '<span class="tag gray">Rascunho</span>') . '</td>'
            . '<td><a class="btn sm" href="' . esc_url(iep_app_url('grade', array('id' => $g->id))) . '">' . ($ges ? 'Abrir' : 'Ver') . '</a></td></tr>';
    }
    $h .= '</tbody></table></div>';
    $paginas = (int) ceil($total / 20);
    if ($paginas > 1) {
        $h .= '<div class="gc-pag">';
        for ($i = 1; $i <= $paginas; $i++) $h .= $i === $pag ? '<b>' . $i . '</b>' : '<a href="' . esc_url(add_query_arg(array_merge(array_filter($f), array('v' => 'grades', 'pg' => $i)), iep_app_url())) . '">' . $i . '</a>';
        $h .= '</div>';
    }
    return $h;
}

function iep_gc_vizinhos($g) {
    global $wpdb;
    $tg = iep_gc_t('grades');
    return array(
        'primeiro' => (int) $wpdb->get_var("SELECT id FROM $tg ORDER BY numero ASC LIMIT 1"),
        'anterior' => $g ? (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $tg WHERE numero<%d ORDER BY numero DESC LIMIT 1", $g->numero)) : 0,
        'proximo'  => $g ? (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $tg WHERE numero>%d ORDER BY numero ASC LIMIT 1", $g->numero)) : 0,
        'ultimo'   => (int) $wpdb->get_var("SELECT id FROM $tg ORDER BY numero DESC LIMIT 1"),
    );
}

function iep_gc_view_grade($u) {
    global $wpdb;
    $ges = iep_gc_gestor();
    $g = isset($_GET['id']) ? iep_gc_grade(absint($_GET['id'])) : null;
    if (!$g && !$ges) return iep_gc_view_lista(false);
    $nmod = $g ? (int) $g->modulos : 4;
    $m = min($nmod, max(1, absint($_GET['m'] ?? 1)));
    $mo = $g ? iep_gc_modulo($g->id, $m) : (object) array('semanas' => '', 'dias' => '', 'duracao_aula' => '');
    $ro = $ges ? '' : ' disabled';

    $nav = iep_gc_vizinhos($g);
    $bnav = function ($rot, $id) { return $id ? '<a class="btn sm" href="' . esc_url(iep_app_url('grade', array('id' => $id))) . '">' . $rot . '</a>' : '<span class="btn sm gc-off">' . $rot . '</span>'; };
    $acoes = '<div class="gc-nav">' . $bnav('« Primeiro', $nav['primeiro']) . $bnav('‹ Anterior', $nav['anterior']) . $bnav('Próximo ›', $nav['proximo']) . $bnav('Último »', $nav['ultimo']) . '</div>';
    if ($g) $acoes .= ' <a class="btn sm" target="_blank" href="' . esc_url(iep_app_url('grade-imprimir', array('id' => $g->id))) . '">Imprimir</a>';
    $acoes .= ' <a class="btn sm" href="' . esc_url(iep_app_url('grades')) . '">Consultar</a>';
    if ($ges) $acoes .= ' <a class="btn sm pri" href="' . esc_url(iep_app_url('grade')) . '">+ Incluir</a>';

    $h = iep_app_head($g ? 'Grade nº ' . (int) $g->numero : 'Nova grade curricular', $g ? $g->descricao : 'Preencha os dados e grave para incluir os componentes', $acoes);
    $msgs = array('grade' => 'Grade gravada.', 'item' => 'Componente gravado.', 'excluido' => 'Componente excluído.', 'copia' => 'Grade copiada. A cópia começa como rascunho.', 'aluno' => 'Aluno vinculado à grade.');
    $erros = array('descricao' => 'Informe a descrição da grade.', 'disciplina' => 'Escolha ou digite a disciplina.', 'confirmar' => 'Para excluir, digite EXCLUIR no campo de confirmação.');
    if (isset($msgs[$_GET['ok'] ?? ''])) $h .= '<div class="aviso ok">' . $msgs[$_GET['ok']] . '</div>';
    if (isset($erros[$_GET['erro'] ?? ''])) $h .= '<div class="aviso erro">' . $erros[$_GET['erro']] . '</div>';

    /* Cabeçalho da grade */
    $v = function ($k, $d = '') use ($g) { return esc_attr($g ? $g->$k : $d); };
    $h .= '<form method="post" class="card gc-cab">' . iep_gc_form_hidden('salvar_grade', array('id' => $g ? $g->id : 0, 'modulo' => $m))
        . '<div class="gc-l1"><label class="f gc-num"><span>Número</span><input type="text" value="' . ($g ? (int) $g->numero : esc_attr(iep_gc_proximo_numero())) . '" disabled></label>'
        . '<label class="f gc-desc"><span>Descrição</span><input type="text" name="descricao" required maxlength="200" value="' . $v('descricao') . '"' . $ro . '></label>'
        . '<label class="f gc-curso"><span>Curso</span><select name="curso_id"' . $ro . '><option value="0">Selecione…</option>' . iep_gc_cursos_opcoes($g ? (int) $g->curso_id : 0) . '</select></label></div>'
        . '<label class="f"><span>Curso não cadastrado no site (opcional)</span><input type="text" name="curso_nome" value="' . $v('curso_nome') . '" placeholder="Ex.: Técnico em Enfermagem"' . $ro . '></label>'
        . '<div class="gc-l2"><fieldset class="gc-box"><legend>Período</legend>';
    foreach (iep_gc_periodos() as $k => $r) $h .= '<label class="chk"><input type="radio" name="periodo" value="' . $k . '"' . checked($g ? $g->periodo : 'noturno', $k, false) . $ro . '> <span>' . $r . '</span></label>';
    $h .= '</fieldset><fieldset class="gc-box"><legend>Módulo ' . $m . '</legend><div class="gc-mini">'
        . '<label class="f"><span>Semanas</span><input type="number" min="0" name="semanas" value="' . esc_attr($mo->semanas) . '"' . $ro . '></label>'
        . '<label class="f"><span>Dias</span><input type="number" min="0" name="dias" value="' . esc_attr($mo->dias) . '"' . $ro . '></label>'
        . '<label class="f"><span>Duração da aula (min)</span><input type="number" min="0" name="duracao_aula" value="' . esc_attr($mo->duracao_aula) . '"' . $ro . '></label></div></fieldset>'
        . '<fieldset class="gc-box"><legend>Estrutura</legend><div class="gc-mini">'
        . '<label class="f"><span>Nº de módulos</span><input type="number" min="1" max="12" name="modulos" value="' . $nmod . '"' . $ro . '></label>'
        . (function_exists('iep_un_lista') ? '<label class="f"><span>Unidade</span><select name="unidade_id"' . $ro . '>' . iep_gc_unidades_opcoes($g ? (int) $g->unidade_id : 0) . '</select></label>' : '')
        . '<label class="f"><span>Visível aos alunos</span><select name="publicada"' . $ro . '><option value="1"' . selected($g ? (int) $g->publicada : 1, 1, false) . '>Sim</option><option value="0"' . selected($g ? (int) $g->publicada : 1, 0, false) . '>Não (rascunho)</option></select></label></div></fieldset></div>'
        . '<label class="f"><span>Fundamento – descrição da lei / ato autorizativo</span><textarea name="fundamento" rows="2"' . $ro . '>' . esc_textarea($g ? (string) $g->fundamento : '') . '</textarea></label>'
        . ($ges ? '<button class="btn pri">' . ($g ? 'Gravar alterações' : 'Incluir grade') . '</button>' : '') . '</form>';

    if (!$g) return $h;

    /* Abas de módulos */
    $h .= '<div class="gc-abas" id="componentes"><span class="muted">Módulos:</span>';
    for ($i = 1; $i <= $nmod; $i++) {
        $t = iep_gc_totais(iep_gc_itens($g->id, $i));
        $h .= '<a class="' . ($i === $m ? 'on' : '') . '" href="' . esc_url(iep_app_url('grade', array('id' => $g->id, 'm' => $i))) . '#componentes">Módulo ' . $i . ' <small>' . $t['n'] . ' · ' . iep_gc_h($t['carga']) . '</small></a>';
    }
    $h .= '</div>';

    /* Componentes curriculares do módulo */
    $itens = iep_gc_itens($g->id, $m);
    $edit = isset($_GET['item']) ? absint($_GET['item']) : 0;
    $ie = null;
    foreach ($itens as $it) if ((int) $it->id === $edit) $ie = $it;
    $h .= '<div class="card"><h2>Componentes curriculares – Módulo ' . $m . '</h2>';
    if ($ges) {
        $h .= '<datalist id="gc-disc">';
        foreach ($wpdb->get_results("SELECT codigo, nome FROM " . iep_gc_t('disciplinas') . " WHERE ativo=1 ORDER BY nome") as $d) $h .= '<option value="' . esc_attr(($d->codigo ? $d->codigo . ' – ' : '') . $d->nome) . '">';
        $h .= '</datalist><form method="post" class="gc-item">' . iep_gc_form_hidden('item', array('id' => $g->id, 'modulo' => $m, 'item_id' => $ie ? $ie->id : 0))
            . '<label class="f gc-seq"><span>Seq.</span><input type="number" min="1" name="seq" value="' . ($ie ? (int) $ie->seq : '') . '" placeholder="auto"></label>'
            . '<label class="f gc-disc"><span>Disciplina <small class="muted">(busque pelo nome ou código; se não existir, é criada)</small></span><input type="text" name="disciplina" list="gc-disc" required value="' . ($ie ? esc_attr(($ie->codigo ? $ie->codigo . ' – ' : '') . $ie->nome) : '') . '" autocomplete="off"></label>'
            . '<label class="f"><span>Aulas</span><input type="number" min="0" name="aulas" value="' . ($ie ? (int) $ie->aulas : '') . '"></label>'
            . '<label class="f"><span>Carga (h)</span><input type="text" inputmode="decimal" name="carga" value="' . ($ie ? esc_attr(str_replace('.', ',', (float) $ie->carga)) : '') . '"></label>'
            . '<label class="f"><span>Estágio (h)</span><input type="text" inputmode="decimal" name="estagio" value="' . ($ie ? esc_attr(str_replace('.', ',', (float) $ie->estagio)) : '') . '"></label>'
            . '<fieldset class="gc-box gc-apura"><legend>Apura nota</legend><label class="chk"><input type="radio" name="apura_nota" value="1"' . checked($ie ? (int) $ie->apura_nota : 1, 1, false) . '> <span>Sim</span></label><label class="chk"><input type="radio" name="apura_nota" value="0"' . checked($ie ? (int) $ie->apura_nota : 1, 0, false) . '> <span>Não</span></label></fieldset>'
            . '<div class="gc-bt"><button class="btn pri">' . ($ie ? 'Gravar' : 'Incluir') . '</button>' . ($ie ? ' <a class="btn" href="' . esc_url(iep_app_url('grade', array('id' => $g->id, 'm' => $m))) . '#componentes">Cancelar</a>' : '') . '</div></form>';
    }
    $h .= iep_gc_tabela_itens($itens, $ges ? $g : null, $m);
    $h .= '</div>';

    /* Resumo geral e operações */
    $tg = iep_gc_totais(iep_gc_itens($g->id));
    $h .= '<div class="grid g3">' . iep_app_kpi('Componentes na grade', (string) $tg['n']) . iep_app_kpi('Carga horária total', iep_gc_h($tg['carga'])) . iep_app_kpi('Estágio total', iep_gc_h($tg['estagio'])) . '</div>';
    if ($ges) {
        $alunos = get_users(array('role__in' => array('iep_aluno', 'subscriber'), 'orderby' => 'display_name', 'number' => 2000, 'fields' => array('ID', 'display_name')));
        $h .= '<div class="grid g3">'
            . '<form method="post" class="card">' . iep_gc_form_hidden('copiar', array('id' => $g->id)) . '<h2>Copiar grade</h2><p class="muted">Cria uma nova grade com os mesmos módulos e componentes (começa como rascunho).</p><button class="btn">Copiar grade</button></form>'
            . '<form method="post" class="card">' . iep_gc_form_hidden('vincular_aluno', array('id' => $g->id)) . '<h2>Vincular aluno</h2><p class="muted">Alunos matriculados no curso já veem a grade. Use para casos avulsos.</p><label class="f"><span>Aluno</span><select name="aluno_id" required><option value="">Selecione…</option>';
        foreach ($alunos as $a) $h .= '<option value="' . (int) $a->ID . '">' . esc_html($a->display_name) . '</option>';
        $h .= '</select></label><button class="btn">Vincular</button></form>'
            . '<form method="post" class="card">' . iep_gc_form_hidden('excluir', array('id' => $g->id)) . '<h2>Excluir grade</h2><p class="muted">Apaga a grade, os módulos e os componentes. Digite EXCLUIR para confirmar.</p><label class="f"><span>Confirmação</span><input type="text" name="confirmar" autocomplete="off"></label><button class="btn gc-perigo">Excluir</button></form></div>';
    }
    return $h;
}

function iep_gc_tabela_itens($itens, $g_edit = null, $m = 1) {
    $h = '<div class="tbl"><table><thead><tr><th class="num">Seq.</th><th>Cód.</th><th>Disciplina</th><th class="num">Aulas</th><th class="num">Carga</th><th class="num">Estágio</th><th>Apura nota</th>' . ($g_edit ? '<th></th>' : '') . '</tr></thead><tbody>';
    if (!$itens) $h .= '<tr><td colspan="' . ($g_edit ? 8 : 7) . '" class="muted">Nenhum componente neste módulo.</td></tr>';
    foreach ($itens as $i) {
        $h .= '<tr><td class="num">' . (int) $i->seq . '</td><td>' . esc_html($i->codigo) . '</td><td><b>' . esc_html($i->nome) . '</b></td><td class="num">' . (int) $i->aulas . '</td>'
            . '<td class="num">' . iep_gc_h($i->carga) . '</td><td class="num">' . ((float) $i->estagio ? iep_gc_h($i->estagio) : '—') . '</td><td>' . ($i->apura_nota ? 'Sim' : 'Não') . '</td>';
        if ($g_edit) {
            $h .= '<td class="gc-acoes"><a class="btn sm" href="' . esc_url(iep_app_url('grade', array('id' => $g_edit->id, 'm' => $m, 'item' => $i->id))) . '#componentes">Editar</a>'
                . '<form method="post" onsubmit="return confirm(\'Excluir este componente?\')">' . iep_gc_form_hidden('item_excluir', array('id' => $g_edit->id, 'modulo' => $m, 'item_id' => $i->id)) . '<button class="btn sm gc-perigo">Excluir</button></form></td>';
        }
        $h .= '</tr>';
    }
    $t = iep_gc_totais($itens);
    if ($itens) $h .= '<tr class="gc-tot"><td colspan="3">Total do módulo</td><td class="num">' . $t['aulas'] . '</td><td class="num">' . iep_gc_h($t['carga']) . '</td><td class="num">' . ((float) $t['estagio'] ? iep_gc_h($t['estagio']) : '—') . '</td><td></td>' . ($g_edit ? '<td></td>' : '') . '</tr>';
    return $h . '</tbody></table></div>';
}

function iep_gc_view_disciplinas() {
    global $wpdb;
    $td = iep_gc_t('disciplinas'); $ti = iep_gc_t('itens');
    $q = isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
    $w = $q !== '' ? $wpdb->prepare(" WHERE d.nome LIKE %s OR d.codigo LIKE %s OR d.area LIKE %s", '%' . $wpdb->esc_like($q) . '%', '%' . $wpdb->esc_like($q) . '%', '%' . $wpdb->esc_like($q) . '%') : '';
    $lista = $wpdb->get_results("SELECT d.*, (SELECT COUNT(DISTINCT i.grade_id) FROM $ti i WHERE i.disciplina_id=d.id) grades FROM $td d$w ORDER BY d.nome LIMIT 500");
    $ed = isset($_GET['id']) ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $td WHERE id=%d", absint($_GET['id']))) : null;
    $h = iep_app_head('Disciplinas', count($lista) . ' disciplina(s)' . ($q !== '' ? ' para “' . $q . '”' : ''));
    if (isset($_GET['ok'])) $h .= '<div class="aviso ok">' . ($_GET['ok'] === 'excluida' ? 'Disciplina excluída.' : 'Disciplina gravada.') . '</div>';
    if (($_GET['erro'] ?? '') === 'em_uso') $h .= '<div class="aviso erro">Esta disciplina está em uso em alguma grade e não pode ser excluída. Inative-a.</div>';
    if (($_GET['erro'] ?? '') === 'nome') $h .= '<div class="aviso erro">Informe o nome da disciplina.</div>';
    $h .= '<form method="get" class="card gc-busca"><input type="hidden" name="v" value="disciplinas"><label class="f gc-q"><span>Buscar</span><input type="search" name="q" value="' . esc_attr($q) . '" placeholder="Nome, código ou área" autofocus></label><div class="gc-bt"><button class="btn pri">Buscar</button> <a class="btn" href="' . esc_url(iep_app_url('disciplinas')) . '">Limpar</a></div></form>';
    $h .= '<div class="grid g21"><div class="tbl"><table><thead><tr><th>Cód.</th><th>Disciplina</th><th>Área</th><th class="num">Grades</th><th>Situação</th><th></th></tr></thead><tbody>';
    if (!$lista) $h .= '<tr><td colspan="6" class="muted">Nenhuma disciplina encontrada.</td></tr>';
    foreach ($lista as $d) {
        $h .= '<tr><td>' . esc_html($d->codigo) . '</td><td><b>' . esc_html($d->nome) . '</b></td><td>' . esc_html($d->area ?: '—') . '</td><td class="num">' . (int) $d->grades . '</td>'
            . '<td>' . ($d->ativo ? '<span class="tag ok">Ativa</span>' : '<span class="tag gray">Inativa</span>') . '</td>'
            . '<td class="gc-acoes"><a class="btn sm" href="' . esc_url(iep_app_url('disciplinas', array('id' => $d->id))) . '">Editar</a>'
            . ((int) $d->grades ? '' : '<form method="post" onsubmit="return confirm(\'Excluir esta disciplina?\')">' . iep_gc_form_hidden('disciplina_excluir', array('disc_id' => $d->id)) . '<button class="btn sm gc-perigo">Excluir</button></form>') . '</td></tr>';
    }
    $h .= '</tbody></table></div><form method="post" class="card">' . iep_gc_form_hidden('disciplina', array('disc_id' => $ed ? $ed->id : 0))
        . '<h2>' . ($ed ? 'Editar disciplina' : 'Nova disciplina') . '</h2>'
        . '<label class="f"><span>Código <small class="muted">(vazio = automático)</small></span><input type="text" name="codigo" maxlength="20" value="' . esc_attr($ed ? $ed->codigo : '') . '"></label>'
        . '<label class="f"><span>Nome</span><input type="text" name="nome" required value="' . esc_attr($ed ? $ed->nome : '') . '"></label>'
        . '<label class="f"><span>Área</span><input type="text" name="area" value="' . esc_attr($ed ? $ed->area : '') . '" placeholder="Ex.: Saúde, Gestão, Tecnologia"></label>'
        . '<label class="f"><span>Ementa</span><textarea name="ementa" rows="4">' . esc_textarea($ed ? (string) $ed->ementa : '') . '</textarea></label>'
        . '<label class="f"><span>Situação</span><select name="ativo"><option value="1"' . selected($ed ? (int) $ed->ativo : 1, 1, false) . '>Ativa</option><option value="0"' . selected($ed ? (int) $ed->ativo : 1, 0, false) . '>Inativa</option></select></label>'
        . '<button class="btn pri">Gravar</button>' . ($ed ? ' <a class="btn" href="' . esc_url(iep_app_url('disciplinas')) . '">Cancelar</a>' : '') . '</form></div>';
    return $h;
}

/** Aluno e responsável: grade dos seus cursos + consulta de todas as grades publicadas. */
function iep_gc_view_aluno($u) {
    $minhas = iep_gc_do_aluno_ou_filhos($u->ID);
    $h = iep_app_head('Grade curricular', $minhas ? 'Disciplinas, módulos e carga horária do seu curso' : 'Consulte as grades curriculares dos cursos do IEP');
    $ver = isset($_GET['id']) ? iep_gc_grade(absint($_GET['id'])) : null;
    if ($ver && !$ver->publicada) $ver = null;
    if (!$ver && count($minhas) === 1 && empty($_GET['q']) && !isset($_GET['todas'])) $ver = $minhas[0];

    if ($minhas) {
        $h .= '<div class="gc-minhas">';
        foreach ($minhas as $g) $h .= '<a class="card gc-chip' . ($ver && (int) $ver->id === (int) $g->id ? ' on' : '') . '" href="' . esc_url(iep_app_url('minha-grade', array('id' => $g->id))) . '"><b>' . esc_html($g->descricao) . '</b><span class="muted">' . esc_html(iep_gc_curso_rotulo($g)) . ' · ' . esc_html(iep_gc_periodos()[$g->periodo] ?? '') . '</span></a>';
        $h .= '</div>';
    }
    if ($ver) {
        $t = iep_gc_totais(iep_gc_itens($ver->id));
        $h .= '<div class="card"><div class="gc-topo"><div><h2>' . esc_html($ver->descricao) . '</h2><div class="muted">Curso: ' . esc_html(iep_gc_curso_rotulo($ver)) . ' · Período: ' . esc_html(iep_gc_periodos()[$ver->periodo] ?? '') . ' · ' . (int) $ver->modulos . ' módulo(s)</div></div>'
            . '<a class="btn sm" target="_blank" href="' . esc_url(iep_app_url('grade-imprimir', array('id' => $ver->id))) . '">Imprimir</a></div>'
            . '<div class="grid g3">' . iep_app_kpi('Disciplinas', (string) $t['n']) . iep_app_kpi('Carga horária', iep_gc_h($t['carga'])) . iep_app_kpi('Estágio', iep_gc_h($t['estagio'])) . '</div>';
        for ($i = 1; $i <= (int) $ver->modulos; $i++) {
            $mo = iep_gc_modulo($ver->id, $i);
            $its = iep_gc_itens($ver->id, $i);
            if (!$its) continue;
            $info = array();
            if ($mo->semanas) $info[] = $mo->semanas . ' semanas';
            if ($mo->dias) $info[] = $mo->dias . ' dias';
            if ($mo->duracao_aula) $info[] = 'aulas de ' . $mo->duracao_aula . ' min';
            $h .= '<h3 class="gc-mod">Módulo ' . $i . ($info ? ' <small class="muted">' . esc_html(implode(' · ', $info)) . '</small>' : '') . '</h3>' . iep_gc_tabela_itens($its);
        }
        if ($ver->fundamento) $h .= '<p class="muted" style="font-size:12.5px;margin-top:12px">Fundamento legal: ' . esc_html($ver->fundamento) . '</p>';
        $h .= '</div>';
    }
    /* Busca completa nas grades publicadas */
    $f = iep_gc_filtros_get();
    $h .= '<h2 class="gc-sub">Consultar outras grades</h2>' . iep_gc_filtros_html($f, 'minha-grade');
    if (array_filter($f) || isset($_GET['todas'])) {
        list($lista, $total) = iep_gc_buscar($f, true, max(1, absint($_GET['pg'] ?? 1)), 50);
        $h .= '<div class="tbl"><table><thead><tr><th>Grade</th><th>Curso</th><th>Período</th><th class="num">Carga total</th><th></th></tr></thead><tbody>';
        if (!$lista) $h .= '<tr><td colspan="5" class="muted">Nenhuma grade encontrada.</td></tr>';
        foreach ($lista as $g) $h .= '<tr><td><b>' . esc_html($g->descricao) . '</b></td><td>' . esc_html(iep_gc_curso_rotulo($g)) . '</td><td>' . esc_html(iep_gc_periodos()[$g->periodo] ?? '') . '</td><td class="num">' . iep_gc_h($g->carga_total) . '</td><td><a class="btn sm" href="' . esc_url(iep_app_url('minha-grade', array('id' => $g->id))) . '">Ver</a></td></tr>';
        $h .= '</tbody></table></div>';
    } else {
        $h .= '<p class="muted"><a href="' . esc_url(iep_app_url('minha-grade', array('todas' => 1))) . '">Ver todas as grades publicadas</a></p>';
    }
    return $h;
}

function iep_gc_html_impressao($g) {
    $t = iep_gc_totais(iep_gc_itens($g->id));
    $h = '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Grade curricular nº ' . (int) $g->numero . '</title><style>'
        . 'body{font-family:Inter,Arial,sans-serif;color:#0f172a;max-width:900px;margin:24px auto;padding:0 16px;font-size:13px}h1{font-size:20px;margin:0}h2{font-size:15px;margin:22px 0 6px}'
        . 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #94a3b8;padding:5px 7px;text-align:left}th{background:#eef3fb}td.n,th.n{text-align:right}.tot td{font-weight:700;background:#f8fafc}'
        . '.cab{display:flex;justify-content:space-between;gap:16px;border-bottom:3px solid #1A5C80;padding-bottom:10px;margin-bottom:10px}.cab img{height:46px;background:#1A5C80;padding:6px 10px;border-radius:8px}'
        . '.m{color:#475569}.bt{text-align:right}@media print{.bt{display:none}}</style></head><body>'
        . '<div class="bt"><button onclick="window.print()">Imprimir</button></div>'
        . '<div class="cab"><div><h1>Grade curricular nº ' . (int) $g->numero . ' – ' . esc_html($g->descricao) . '</h1><div class="m">Curso: ' . esc_html(iep_gc_curso_rotulo($g)) . ' · Período: ' . esc_html(iep_gc_periodos()[$g->periodo] ?? '') . ' · Unidade: ' . esc_html(iep_gc_unidade_rotulo((int) $g->unidade_id)) . '</div></div>'
        . '<img src="' . esc_url(content_url('uploads/2026/11/iep-logo-branco.png')) . '" alt="IEP"></div>'
        . '<div>Carga horária total: <b>' . iep_gc_h($t['carga']) . '</b> · Estágio: <b>' . iep_gc_h($t['estagio']) . '</b> · Disciplinas: <b>' . $t['n'] . '</b></div>';
    for ($i = 1; $i <= (int) $g->modulos; $i++) {
        $its = iep_gc_itens($g->id, $i);
        $mo = iep_gc_modulo($g->id, $i);
        $h .= '<h2>Módulo ' . $i . ' <span class="m" style="font-weight:400">' . ($mo->semanas ? $mo->semanas . ' semanas · ' : '') . ($mo->dias ? $mo->dias . ' dias · ' : '') . ($mo->duracao_aula ? 'aulas de ' . $mo->duracao_aula . ' min' : '') . '</span></h2>';
        $h .= '<table><thead><tr><th class="n">Seq.</th><th>Cód.</th><th>Disciplina</th><th class="n">Aulas</th><th class="n">Carga</th><th class="n">Estágio</th><th>Apura nota</th></tr></thead><tbody>';
        if (!$its) $h .= '<tr><td colspan="7" class="m">Sem componentes.</td></tr>';
        foreach ($its as $x) $h .= '<tr><td class="n">' . (int) $x->seq . '</td><td>' . esc_html($x->codigo) . '</td><td>' . esc_html($x->nome) . '</td><td class="n">' . (int) $x->aulas . '</td><td class="n">' . iep_gc_h($x->carga) . '</td><td class="n">' . ((float) $x->estagio ? iep_gc_h($x->estagio) : '—') . '</td><td>' . ($x->apura_nota ? 'Sim' : 'Não') . '</td></tr>';
        $tm = iep_gc_totais($its);
        if ($its) $h .= '<tr class="tot"><td colspan="3">Total do módulo</td><td class="n">' . $tm['aulas'] . '</td><td class="n">' . iep_gc_h($tm['carga']) . '</td><td class="n">' . iep_gc_h($tm['estagio']) . '</td><td></td></tr>';
        $h .= '</tbody></table>';
    }
    if ($g->fundamento) $h .= '<p class="m" style="margin-top:18px">Fundamento legal: ' . esc_html($g->fundamento) . '</p>';
    return $h . '<p class="m" style="margin-top:24px;font-size:11px">Emitido em ' . esc_html(current_time('d/m/Y H:i')) . ' · IEP Sistema de Ensino</p></body></html>';
}

function iep_gc_css() {
    return '
.gc-busca{display:grid;grid-template-columns:2fr repeat(5,minmax(130px,1fr)) auto;gap:10px;align-items:end;margin-bottom:14px}.gc-busca .f{margin:0}.gc-bt{display:flex;gap:6px;align-items:end;padding-bottom:2px}
.gc-cab .gc-l1{display:grid;grid-template-columns:110px 2fr 1.4fr;gap:10px}.gc-l2{display:grid;grid-template-columns:1fr 1.6fr 1.6fr;gap:12px;margin:8px 0}
.gc-box{border:1.5px solid var(--line);border-radius:12px;padding:8px 12px 10px;margin:0}.gc-box legend{font-weight:700;font-size:12.5px;color:var(--brand-700);padding:0 6px}
.gc-mini{display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:8px}.gc-mini .f{margin:0}
.gc-abas{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:16px 0 10px}.gc-abas a{display:flex;flex-direction:column;padding:8px 14px;border-radius:10px;border:1.5px solid var(--line);text-decoration:none;color:var(--text);font-weight:700;background:#fff}
.gc-abas a small{font-weight:500;color:var(--muted);font-size:11.5px}.gc-abas a.on{border-color:var(--brand);background:var(--brand);color:#fff}.gc-abas a.on small{color:#e6f0f7}
.gc-item{display:grid;grid-template-columns:80px 2.4fr 90px 100px 100px 150px auto;gap:10px;align-items:end;margin-bottom:14px}.gc-item .f{margin:0}.gc-apura{padding:6px 10px}
.gc-acoes{display:flex;gap:6px;flex-wrap:wrap}.gc-acoes form{margin:0}.gc-perigo{color:#b91c1c!important;border-color:#fecaca!important}
.gc-tot td{font-weight:800;background:#f6f9fc}.gc-nav{display:inline-flex;gap:4px}.gc-off{opacity:.45;pointer-events:none}
.gc-pag{display:flex;gap:6px;margin-top:12px}.gc-pag a,.gc-pag b{padding:6px 11px;border-radius:8px;border:1px solid var(--line);text-decoration:none}.gc-pag b{background:var(--brand);color:#fff}
.gc-minhas{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px;margin-bottom:14px}.gc-chip{display:flex;flex-direction:column;gap:4px;text-decoration:none;color:var(--text)}.gc-chip.on{outline:2px solid var(--brand)}
.gc-topo{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;margin-bottom:12px}.gc-mod{margin:18px 0 8px;font-size:16px}.gc-sub{margin:22px 0 10px}
@media(max-width:1100px){.gc-busca{grid-template-columns:1fr 1fr}.gc-busca .gc-q{grid-column:1/-1}.gc-item{grid-template-columns:1fr 1fr}.gc-item .gc-disc{grid-column:1/-1}.gc-cab .gc-l1,.gc-l2{grid-template-columns:1fr}}';
}
