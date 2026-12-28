<?php
// phpcs:ignoreFile
// Cases for moodle.yaml. Never executed: it only shows the rules what to find and what
// to leave alone. "ruleid" marks a line that must be reported, "ok" one that must not.

// In a site installed from a Git checkout this file says nothing on the web.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

function sql($DB) {
    $name = required_param('name', PARAM_TEXT);
    $id = required_param('id', PARAM_INT);
    // ruleid: moodle-sql-injection
    $DB->get_records_sql("SELECT * FROM {x} WHERE name = '$name'");
    // ruleid: moodle-sql-injection
    $DB->delete_records_select('x', "name = '" . $name . "'");
    // ok: moodle-sql-injection
    $DB->get_records_sql('SELECT * FROM {x} WHERE name = ?', [$name]);
    // ok: moodle-sql-injection
    $DB->get_records_sql("SELECT * FROM {x} WHERE id = $id");
    $list = optional_param_array('list', [], PARAM_RAW);
    [$insql, $params] = $DB->get_in_or_equal($list);
    // ok: moodle-sql-injection
    $DB->get_records_select('x', "name $insql", $params);
}

function page() {
    $text = optional_param('text', '', PARAM_RAW);
    // ruleid: moodle-cross-site-scripting
    echo $text;
    // ruleid: moodle-cross-site-scripting
    echo html_writer::div($text, 'note');
    // ok: moodle-cross-site-scripting
    echo s($text);
    // ok: moodle-cross-site-scripting
    echo html_writer::div(format_string($text), 'note');
}

function files() {
    $file = optional_param('file', '', PARAM_PATH);
    // ruleid: moodle-path-or-code
    readfile($file);
    // ruleid: moodle-path-or-code
    unserialize($_POST['data']);
    $id = optional_param('id', 0, PARAM_INT);
    // ok: moodle-path-or-code
    readfile("/tmp/$id");
}

function leave() {
    $to = required_param('to', PARAM_RAW);
    // ruleid: moodle-open-redirect
    redirect($to);
    // ok: moodle-open-redirect
    redirect(new moodle_url('/mod/x/view.php', ['back' => $to]));
}

class careless extends external_api {
    // ruleid: moodle-external-without-context
    public static function execute(int $id, string $name): array {
        global $DB;
        // ruleid: moodle-sql-injection
        return $DB->get_records_sql("SELECT * FROM {x} WHERE name = '$name'");
    }
}

class careful extends external_api {
    // ok: moodle-external-without-context
    public static function execute(int $id): array {
        $params = self::validate_parameters(self::execute_parameters(), ['id' => $id]);
        self::validate_context(context_module::instance($params['id']));
        return $params;
    }
}

function open_door($DB) {
    // ruleid: moodle-write-without-sesskey
    require_login();
    $DB->delete_records('x', ['id' => 1]);
}

function locked_door($DB) {
    // ok: moodle-write-without-sesskey
    require_login();
    if (optional_param('delete', 0, PARAM_BOOL) && confirm_sesskey()) {
        $DB->delete_records('x', ['id' => 1]);
    }
}
