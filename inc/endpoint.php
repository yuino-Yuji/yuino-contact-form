<?php
/**
 * Yuino Contact Form: 送信の受け口（wp-admin を通らない）
 *
 * これまでフォームは wp-admin/admin-post.php に送っていた。ところが wp-admin は、
 * セキュリティの設定で「ログインしていない人」から閉じられることが多い。
 * - SiteGuard WP Plugin の「管理ページアクセス制限」：24 時間以内にログインした IP 以外は 404
 *   （除外パスの既定は admin-ajax.php などで、admin-post.php は入っていない）
 * - レンタルサーバーの管理画面の保護（国外 IP・データセンターの IP の遮断、BASIC 認証など）
 * 閉じられると、ログインしていない訪問者だけがフォームを送れなくなる。設定した本人はログインしているので
 * 正常に見え、気づけない（2026-10〜12 に本番で約 2 か月、送信できない状態が続いた）。
 *
 * そこでフォームは、フォームを置いたページ自身の URL に送り、WordPress がページを探し始める前
 * （wp_loaded）に受け取って処理する。処理はすべてリダイレクトで終わる（PRG）ので、
 * 送った項目名（name・email など）がクエリ変数として読まれて 404 になる問題（固定ページに直接
 * POST したときの不具合）は起きない。
 *
 * admin-post.php の受け口（handler.php）は残してある。キャッシュに残った古いページや、
 * このしくみを止めた場合（下記のフィルター）からの送信も、これまでどおり受け付ける。
 */

if (!defined('ABSPATH')) {
  exit;
}

/**
 * wp-admin を通らない受け口を使うか。
 *
 * false を返すと、これまでどおり admin-post.php に送る。
 *
 * @param bool $use 既定 true
 */
function ycf_use_front_endpoint() {
  return (bool) apply_filters('ycf_use_front_endpoint', true);
}

/**
 * フォームの送信先の URL。
 *
 * フォームを置いたページの URL（アンカーなし）。テンプレートの form の action に使う。
 *
 * @param string $form_key 登録済みフォームキー
 */
function ycf_get_action_url($form_key) {
  if (!ycf_use_front_endpoint()) {
    return admin_url('admin-post.php');
  }
  $url = ycf_get_form_url($form_key);
  $pos = strpos($url, '#');
  if ($pos !== false) {
    $url = substr($url, 0, $pos);
  }

  /**
   * フォームの送信先の URL。
   *
   * @param string $url      既定はフォームを置いたページの URL
   * @param string $form_key 登録済みフォームキー
   */
  return (string) apply_filters('ycf_action_url', $url, $form_key);
}

/**
 * フォームを置いたページ（など、フロントの URL）に送られた YCF の送信を受け取る。
 *
 * wp_loaded は、プラグイン・テーマ・ユーザーの読み込みが済み、リクエストの解析（parse_request）より前。
 * フォームの登録（テーマの functions.php の ycf_register_forms）も、nonce の確かめも使える。
 */
add_action('wp_loaded', 'ycf_handle_front_endpoint');
function ycf_handle_front_endpoint() {
  if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
    return;
  }
  if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper((string) $_SERVER['REQUEST_METHOD']) !== 'POST') {
    return;
  }
  if (!ycf_use_front_endpoint()) {
    return;
  }

  // action と ycf_form の両方があるときだけ YCF の送信とみなす（他のプラグインの POST を横取りしない）
  $action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
  if (!isset($_POST['ycf_form'])) {
    return;
  }

  if ($action === YCF_ACTION_INPUT) {
    ycf_handle_input();   // リダイレクトして exit する
  } elseif ($action === YCF_ACTION_SUBMIT) {
    ycf_handle_submit();  // リダイレクトして exit する
  }
}

/**
 * YCF のテンプレートを描いている間だけ、admin_url('admin-post.php') を新しい受け口に読み替える。
 *
 * テーマで上書きしたテンプレート（themes/<theme>/yuino-contact-form/form-input.php など）の多くは、
 * 送信先を admin_url('admin-post.php') と直接書いている。テーマを直さなくても新しい受け口に
 * 送られるよう、描画中に限って読み替える（描画の外では一切変えないので、他のプラグインや
 * 管理画面の admin-post.php には影響しない）。
 */
function ycf_render_context_push($form_key) {
  $GLOBALS['ycf_render_stack'][] = (string) $form_key;
}

function ycf_render_context_pop() {
  if (!empty($GLOBALS['ycf_render_stack'])) {
    array_pop($GLOBALS['ycf_render_stack']);
  }
}

function ycf_render_context_form() {
  if (empty($GLOBALS['ycf_render_stack'])) {
    return '';
  }
  return (string) end($GLOBALS['ycf_render_stack']);
}

add_filter('admin_url', 'ycf_filter_admin_post_url', 10, 2);
function ycf_filter_admin_post_url($url, $path) {
  if (is_admin() || $path !== 'admin-post.php') {
    return $url;
  }
  $form_key = ycf_render_context_form();
  if ($form_key === '' || !ycf_form_exists($form_key) || !ycf_use_front_endpoint()) {
    return $url;
  }
  return ycf_get_action_url($form_key);
}
