<?php
/*
Plugin Name: Reservas Pro (Restaurante)
Description: Plugin profesional de reservas con estados, panel admin, cancelacion por token, emails y control de capacidad.
Version: 2.0
Author: Equipo Proyecto
*/

if (!defined('ABSPATH')) exit; // Seguridad: evita acceso directo al archivo

// ======================================================
// 1) CONSTANTES BASICAS
// ======================================================
define('RR_VERSION', '2.0');
define('RR_TABLE', 'reservas'); // Se convierte en wp_reservas con el prefijo

// Estados permitidos (estilo profesional)
function rr_estados_validos() {
  return array('PENDING', 'CONFIRMED', 'CANCELLED', 'NO_SHOW', 'COMPLETED');
}

// ======================================================
// 2) ACTIVACION: CREAR / ACTUALIZAR TABLA
// ======================================================
register_activation_hook(__FILE__, 'rr_activate_plugin');

function rr_activate_plugin() {
  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  // Charset/collation segun la BD de WordPress
  $charset_collate = $wpdb->get_charset_collate();

  // Tabla con campos "pro"
  // - estado: para flujo real
  // - token_cancelacion: para cancelacion por enlace
  // - created_at / updated_at: trazabilidad
  $sql = "CREATE TABLE $table (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL,
    telefono VARCHAR(30) NOT NULL,
    fecha DATETIME NOT NULL,
    personas INT NOT NULL,
    mensaje TEXT NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    token_cancelacion VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    KEY fecha_idx (fecha),
    KEY estado_idx (estado),
    UNIQUE KEY token_unique (token_cancelacion)
  ) $charset_collate;";

  require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
  dbDelta($sql);

  // Opciones por defecto (capacidad por franja y duracion)
  add_option('rr_capacidad_por_slot', 40);   // max comensales por franja
  add_option('rr_slot_minutos', 30);         // tamaño de franja (30 min)
  add_option('rr_duracion_minutos', 90);     // duracion estimada de mesa
  add_option('rr_email_admin', get_option('admin_email')); // email del restaurante
  add_option('rr_emails_activos', 1);        // 1 = enviar emails
}

// ======================================================
// 3) HELPERS: token, sanitizado, fecha, capacidad
// ======================================================
function rr_generar_token() {
  // Token seguro para cancelacion (64 chars hex)
  return bin2hex(random_bytes(32));
}

function rr_normalizar_fecha_datetime_local($fecha_raw) {
  // datetime-local manda: YYYY-MM-DDTHH:MM
  // Lo convertimos a: YYYY-MM-DD HH:MM:SS
  $fecha_raw = sanitize_text_field($fecha_raw);
  $fecha_raw = str_replace('T', ' ', $fecha_raw);
  if (strlen($fecha_raw) === 16) $fecha_raw .= ':00';
  return $fecha_raw;
}

function rr_validar_telefono($tel) {
  // Permite numeros, espacios, +, -, ()
  $tel = sanitize_text_field($tel);
  return preg_match('/^[0-9+\-\s\(\)]{6,30}$/', $tel) ? $tel : false;
}

function rr_slot_inicio($datetime_str, $slot_minutos) {
  // Redondea hacia abajo al inicio del slot (ej: 30 min)
  $ts = strtotime($datetime_str);
  if ($ts === false) return false;
  $slot = $slot_minutos * 60;
  $inicio = floor($ts / $slot) * $slot;
  return date('Y-m-d H:i:s', $inicio);
}

function rr_slot_fin($slot_inicio_str, $slot_minutos) {
  $ts = strtotime($slot_inicio_str);
  if ($ts === false) return false;
  return date('Y-m-d H:i:s', $ts + ($slot_minutos * 60));
}

function rr_capacidad_disponible($fecha_reserva, $personas) {
  // Control de capacidad por franja (tipo restaurante real)
  // Sumamos personas de reservas no canceladas en el mismo slot
  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  $capacidad = intval(get_option('rr_capacidad_por_slot', 40));
  $slot_min = intval(get_option('rr_slot_minutos', 30));

  $slot_inicio = rr_slot_inicio($fecha_reserva, $slot_min);
  if (!$slot_inicio) return false;
  $slot_fin = rr_slot_fin($slot_inicio, $slot_min);

  // Contamos personas en el slot, excluyendo CANCELLED
  $ocupado = (int)$wpdb->get_var($wpdb->prepare(
    "SELECT COALESCE(SUM(personas),0) FROM $table
     WHERE fecha >= %s AND fecha < %s AND estado IN ('PENDING','CONFIRMED','COMPLETED','NO_SHOW')",
    $slot_inicio, $slot_fin
  ));

  return ($ocupado + $personas) <= $capacidad;
}

// ======================================================
// 4) SHORTCODE FORMULARIO
// ======================================================
add_shortcode('formulario_reserva', 'rr_render_formulario');

function rr_render_formulario() {
  ob_start();

  // Procesar envio
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rr_submit'])) {
    $resultado = rr_procesar_formulario();
    echo $resultado; // muestra mensaje final
  }

  // Formulario
  ?>
  <form method="post" style="max-width:520px;">
    <?php wp_nonce_field('rr_reserva_action', 'rr_reserva_nonce'); ?>

    <label>Nombre</label><br>
    <input type="text" name="nombre" required style="width:100%;"><br><br>

    <label>Email</label><br>
    <input type="email" name="email" required style="width:100%;"><br><br>

    <label>Telefono</label><br>
    <input type="text" name="telefono" required style="width:100%;" placeholder="+34 600 000 000"><br><br>

    <label>Fecha y hora</label><br>
    <input type="datetime-local" name="fecha" required style="width:100%;"><br><br>

    <label>Personas</label><br>
    <input type="number" name="personas" min="1" max="50" required style="width:100%;"><br><br>

    <label>Mensaje (opcional)</label><br>
    <textarea name="mensaje" style="width:100%;" rows="3"></textarea><br><br>

    <!-- Honeypot anti-bots: campo oculto -->
    <div style="display:none;">
      <label>Deja este campo vacio</label>
      <input type="text" name="rr_hp" value="">
    </div>

    <input type="submit" name="rr_submit" value="Reservar" style="padding:10px 14px;">
  </form>
  <?php

  return ob_get_clean();
}

function rr_procesar_formulario() {
  // 1) Seguridad nonce
  if (!isset($_POST['rr_reserva_nonce']) || !wp_verify_nonce($_POST['rr_reserva_nonce'], 'rr_reserva_action')) {
    return "<p>Error de seguridad (nonce). Recarga la pagina e intentalo otra vez.</p>";
  }

  // 2) Honeypot anti bots
  if (!empty($_POST['rr_hp'])) {
    return "<p>Error al enviar el formulario.</p>";
  }

  // 3) Sanitizar y validar
  $nombre = sanitize_text_field($_POST['nombre'] ?? '');
  $email  = sanitize_email($_POST['email'] ?? '');
  $tel    = rr_validar_telefono($_POST['telefono'] ?? '');
  $fecha  = rr_normalizar_fecha_datetime_local($_POST['fecha'] ?? '');
  $personas = intval($_POST['personas'] ?? 0);
  $mensaje  = sanitize_textarea_field($_POST['mensaje'] ?? '');

  if (!$nombre || !$email || !$tel || !$fecha || $personas <= 0) {
    return "<p>Datos invalidos. Revisa el formulario.</p>";
  }

  // 4) Validar que la fecha sea futura (minimo 5 min)
  $ts = strtotime($fecha);
  if ($ts === false || $ts < (time() + 300)) {
    return "<p>La fecha debe ser futura (minimo 5 minutos).</p>";
  }

  // 5) Control de capacidad por franja
  if (!rr_capacidad_disponible($fecha, $personas)) {
    return "<p>Lo sentimos, no hay disponibilidad en esa franja horaria. Prueba otra hora.</p>";
  }

  // 6) Guardar en BD
  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  $token = rr_generar_token();
  $now = current_time('mysql');

  $ok = $wpdb->insert($table, array(
    'nombre' => $nombre,
    'email' => $email,
    'telefono' => $tel,
    'fecha' => $fecha,
    'personas' => $personas,
    'mensaje' => $mensaje,
    'estado' => 'PENDING',
    'token_cancelacion' => $token,
    'created_at' => $now,
    'updated_at' => $now
  ));

  if (!$ok) {
    return "<p>Error guardando la reserva. Intentalo mas tarde.</p>";
  }

  // 7) Link cancelacion
  $cancel_url = add_query_arg('rr_cancel', $token, home_url('/'));

  // 8) Emails (si estan activos)
  if (intval(get_option('rr_emails_activos', 1)) === 1) {
    rr_enviar_emails_nueva_reserva($nombre, $email, $tel, $fecha, $personas, $cancel_url);
  }

  return "<p><strong>Reserva enviada correctamente.</strong> Estado: PENDIENTE.</p>
          <p>Si necesitas cancelar: <a href='" . esc_url($cancel_url) . "'>Cancelar reserva</a></p>";
}

function rr_enviar_emails_nueva_reserva($nombre, $email, $tel, $fecha, $personas, $cancel_url) {
  $admin = sanitize_email(get_option('rr_email_admin', get_option('admin_email')));

  $asunto_admin = "Nueva reserva (pendiente) - $nombre";
  $msg_admin = "Nueva reserva recibida:\n\nNombre: $nombre\nEmail: $email\nTelefono: $tel\nFecha: $fecha\nPersonas: $personas\n\nCancelar (cliente): $cancel_url\n";
  @wp_mail($admin, $asunto_admin, $msg_admin);

  $asunto_cli = "Reserva recibida - Restaurante Amazonas";
  $msg_cli = "Hola $nombre,\n\nHemos recibido tu reserva y esta pendiente de confirmacion.\n\nFecha: $fecha\nPersonas: $personas\n\nSi necesitas cancelar:\n$cancel_url\n\nGracias.";
  @wp_mail($email, $asunto_cli, $msg_cli);
}

// ======================================================
// 5) CANCELACION POR TOKEN (CLIENTE)
// ======================================================
add_action('init', 'rr_handle_cancelacion_token');

function rr_handle_cancelacion_token() {
  if (!isset($_GET['rr_cancel'])) return;

  $token = sanitize_text_field($_GET['rr_cancel']);
  if (strlen($token) < 20) return;

  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  // Solo permitimos cancelar si esta PENDING o CONFIRMED
  $res = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE token_cancelacion=%s", $token));
  if (!$res) {
    // No mostramos datos para no filtrar info
    wp_die('Token no valido.');
  }

  if (!in_array($res->estado, array('PENDING','CONFIRMED'), true)) {
    wp_die('Esta reserva ya no se puede cancelar.');
  }

  $now = current_time('mysql');
  $wpdb->update($table,
    array('estado' => 'CANCELLED', 'updated_at' => $now),
    array('id' => $res->id)
  );

  wp_die('Reserva cancelada correctamente. Puedes cerrar esta pagina.');
}

// ======================================================
// 6) PANEL ADMIN: LISTADO + ACCIONES + CSV + AJUSTES
// ======================================================
add_action('admin_menu', 'rr_admin_menu');

function rr_admin_menu() {
  add_menu_page(
    'Reservas',
    'Reservas',
    'manage_options',
    'rr_reservas',
    'rr_admin_page_listado',
    'dashicons-calendar-alt',
    26
  );

  add_submenu_page(
    'rr_reservas',
    'Ajustes Reservas',
    'Ajustes',
    'manage_options',
    'rr_reservas_settings',
    'rr_admin_page_settings'
  );
}

function rr_admin_page_listado() {
  if (!current_user_can('manage_options')) return;

  // Procesar acciones (confirmar/cancelar/no_show/completed)
  rr_admin_handle_actions();

  // Export CSV si lo piden
  if (isset($_GET['rr_export']) && $_GET['rr_export'] === 'csv') {
    rr_admin_export_csv();
    exit;
  }

  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  $estado = sanitize_text_field($_GET['estado'] ?? '');
  $fecha = sanitize_text_field($_GET['fecha'] ?? ''); // YYYY-MM-DD

  $where = "WHERE 1=1 ";
  $params = array();

  if ($estado && in_array($estado, rr_estados_validos(), true)) {
    $where .= "AND estado=%s ";
    $params[] = $estado;
  }

  if ($fecha && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
    $where .= "AND DATE(fecha)=%s ";
    $params[] = $fecha;
  }

  $sql = "SELECT * FROM $table $where ORDER BY fecha DESC LIMIT 200";
  $reservas = $params ? $wpdb->get_results($wpdb->prepare($sql, ...$params)) : $wpdb->get_results($sql);

  $export_url = add_query_arg(array('page'=>'rr_reservas','rr_export'=>'csv'), admin_url('admin.php'));

  echo "<div class='wrap'><h1>Reservas</h1>";

  // Filtros
  echo "<form method='get' style='margin:10px 0;'>";
  echo "<input type='hidden' name='page' value='rr_reservas' />";
  echo "Estado: <select name='estado'>
          <option value=''>Todos</option>";
  foreach (rr_estados_validos() as $st) {
    $sel = ($st === $estado) ? "selected" : "";
    echo "<option value='".esc_attr($st)."' $sel>".esc_html($st)."</option>";
  }
  echo "</select> ";

  echo "Fecha: <input type='date' name='fecha' value='".esc_attr($fecha)."' /> ";
  echo "<button class='button'>Filtrar</button> ";
  echo "<a class='button button-secondary' href='".esc_url($export_url)."'>Exportar CSV</a>";
  echo "</form>";

  // Tabla
  echo "<table class='widefat striped'>";
  echo "<thead><tr>
        <th>ID</th><th>Fecha</th><th>Nombre</th><th>Email</th><th>Telefono</th>
        <th>Personas</th><th>Estado</th><th>Acciones</th>
        </tr></thead><tbody>";

  if (!$reservas) {
    echo "<tr><td colspan='8'>No hay reservas.</td></tr>";
  } else {
    foreach ($reservas as $r) {
      $acciones = rr_admin_actions_links($r->id, $r->estado);
      echo "<tr>
        <td>".intval($r->id)."</td>
        <td>".esc_html($r->fecha)."</td>
        <td>".esc_html($r->nombre)."</td>
        <td>".esc_html($r->email)."</td>
        <td>".esc_html($r->telefono)."</td>
        <td>".intval($r->personas)."</td>
        <td><strong>".esc_html($r->estado)."</strong></td>
        <td>$acciones</td>
      </tr>";
    }
  }

  echo "</tbody></table></div>";
}

function rr_admin_actions_links($id, $estado_actual) {
  $base = admin_url('admin.php?page=rr_reservas');
  $nonce = wp_create_nonce('rr_admin_action');

  // Acciones tipicas segun estado
  $links = array();

  if (in_array($estado_actual, array('PENDING'), true)) {
    $links[] = "<a href='".esc_url(add_query_arg(array('rr_action'=>'confirm','id'=>$id,'_wpnonce'=>$nonce), $base))."'>Confirmar</a>";
    $links[] = "<a href='".esc_url(add_query_arg(array('rr_action'=>'cancel','id'=>$id,'_wpnonce'=>$nonce), $base))."'>Cancelar</a>";
  } elseif (in_array($estado_actual, array('CONFIRMED'), true)) {
    $links[] = "<a href='".esc_url(add_query_arg(array('rr_action'=>'complete','id'=>$id,'_wpnonce'=>$nonce), $base))."'>Completar</a>";
    $links[] = "<a href='".esc_url(add_query_arg(array('rr_action'=>'noshow','id'=>$id,'_wpnonce'=>$nonce), $base))."'>No-show</a>";
    $links[] = "<a href='".esc_url(add_query_arg(array('rr_action'=>'cancel','id'=>$id,'_wpnonce'=>$nonce), $base))."'>Cancelar</a>";
  } else {
    $links[] = "-";
  }

  return implode(" | ", $links);
}

function rr_admin_handle_actions() {
  if (!isset($_GET['rr_action'], $_GET['id'], $_GET['_wpnonce'])) return;
  if (!current_user_can('manage_options')) return;
  if (!wp_verify_nonce($_GET['_wpnonce'], 'rr_admin_action')) return;

  $action = sanitize_text_field($_GET['rr_action']);
  $id = intval($_GET['id']);
  if ($id <= 0) return;

  $map = array(
    'confirm' => 'CONFIRMED',
    'cancel'  => 'CANCELLED',
    'noshow'  => 'NO_SHOW',
    'complete'=> 'COMPLETED',
  );

  if (!isset($map[$action])) return;

  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  $now = current_time('mysql');
  $wpdb->update($table,
    array('estado' => $map[$action], 'updated_at' => $now),
    array('id' => $id)
  );
}

function rr_admin_export_csv() {
  if (!current_user_can('manage_options')) return;

  global $wpdb;
  $table = $wpdb->prefix . RR_TABLE;

  $reservas = $wpdb->get_results("SELECT id, nombre, email, telefono, fecha, personas, estado, created_at FROM $table ORDER BY fecha DESC", ARRAY_A);

  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename=reservas.csv');

  $out = fopen('php://output', 'w');
  fputcsv($out, array('id','nombre','email','telefono','fecha','personas','estado','created_at'));

  foreach ($reservas as $r) {
    fputcsv($out, $r);
  }
  fclose($out);
}

function rr_admin_page_settings() {
  if (!current_user_can('manage_options')) return;

  // Guardar ajustes
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rr_save_settings'])) {
    check_admin_referer('rr_settings_action', 'rr_settings_nonce');

    update_option('rr_capacidad_por_slot', intval($_POST['rr_capacidad_por_slot'] ?? 40));
    update_option('rr_slot_minutos', intval($_POST['rr_slot_minutos'] ?? 30));
    update_option('rr_duracion_minutos', intval($_POST['rr_duracion_minutos'] ?? 90));
    update_option('rr_email_admin', sanitize_email($_POST['rr_email_admin'] ?? get_option('admin_email')));
    update_option('rr_emails_activos', isset($_POST['rr_emails_activos']) ? 1 : 0);

    echo "<div class='updated'><p>Ajustes guardados.</p></div>";
  }

  $cap = intval(get_option('rr_capacidad_por_slot', 40));
  $slot = intval(get_option('rr_slot_minutos', 30));
  $dur = intval(get_option('rr_duracion_minutos', 90));
  $email_admin = esc_attr(get_option('rr_email_admin', get_option('admin_email')));
  $emails_on = intval(get_option('rr_emails_activos', 1));

  echo "<div class='wrap'><h1>Ajustes Reservas</h1>";
  echo "<form method='post'>";
  wp_nonce_field('rr_settings_action', 'rr_settings_nonce');

  echo "<table class='form-table'>
    <tr><th>Capacidad por franja</th><td><input type='number' name='rr_capacidad_por_slot' value='$cap' min='1' /></td></tr>
    <tr><th>Slot (minutos)</th><td><input type='number' name='rr_slot_minutos' value='$slot' min='5' /></td></tr>
    <tr><th>Duracion mesa (minutos)</th><td><input type='number' name='rr_duracion_minutos' value='$dur' min='30' /></td></tr>
    <tr><th>Email admin</th><td><input type='email' name='rr_email_admin' value='$email_admin' /></td></tr>
    <tr><th>Enviar emails</th><td><label><input type='checkbox' name='rr_emails_activos' ".checked(1,$emails_on,false)." /> Activado</label></td></tr>
  </table>";

  echo "<p><button class='button button-primary' name='rr_save_settings'>Guardar</button></p>";
  echo "</form></div>";
}
