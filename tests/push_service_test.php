<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_vimipad;

use mod_vimipad\external\get_push_subscription;
use mod_vimipad\local\service\operation_service;
use mod_vimipad\local\service\push_service;

/**
 * Tests for the optional Mercure push service.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\push_service
 * @covers     \mod_vimipad\local\push_url_setting
 * @covers     \mod_vimipad\external\get_push_subscription
 */
final class push_service_test extends \advanced_testcase {
    /**
     * Decode a JWT into [header, payload] and verify its HS256 signature.
     *
     * @param string $jwt The token.
     * @param string $key The shared secret.
     * @return array{0: array, 1: array}
     */
    private function decode(string $jwt, string $key): array {
        [$h, $p, $s] = explode('.', $jwt);
        $b64 = static fn(string $x): string => base64_decode(strtr($x, '-_', '+/'));
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$p", $key, true)), '+/', '-_'), '=');
        $this->assertSame($expected, $s, 'JWT signature must verify');
        return [json_decode($b64($h), true), json_decode($b64($p), true)];
    }

    /**
     * Off unless enabled, endpoint and key are all set.
     *
     * @return void
     */
    public function test_gating(): void {
        $this->resetAfterTest();
        $this->assertFalse(push_service::is_enabled());
        $this->assertSame('', push_service::subscriber_token(7));

        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushendpoint', 'https://hub.example/.well-known/mercure', 'mod_vimipad');
        $this->assertFalse(push_service::is_enabled(), 'still off without a key');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');
        $this->assertTrue(push_service::is_enabled());

        // The browser sends a token there, so the way has to be encrypted.
        global $CFG;
        $CFG->wwwroot = 'http://localhost:8000/moodle';
        $bad = [
            'http://hub.example/hub', 'http://localhost.example/hub', 'ftp://hub.example', '//hub.example', '', 'https://',
            'http://localhost:1@hub.example/', 'https://moodle@hub.example/', 'https://hub.example\\@evil.example/',
            "https://hub.example/\n", 'https:/hub.example', 'javascript://localhost/%0aalert(1)',
        ];
        foreach ($bad as $url) {
            set_config('pushendpoint', $url, 'mod_vimipad');
            $this->assertFalse(push_service::is_enabled(), $url);
            $this->assertSame('', push_service::subscriber_token(7));
        }
        $here = ['http://127.0.0.1:9/hub', 'http://localhost/hub', 'http://[::1]:9/hub', 'HTTP://LOCALHOST/hub'];
        foreach ([...$here, 'https://hub.example', 'https://[2001:db8::1]/hub'] as $url) {
            set_config('pushendpoint', $url, 'mod_vimipad');
            $this->assertTrue(push_service::is_enabled(), $url);
        }
        // On a site that others can reach, "localhost" would be the computer of each visitor.
        $CFG->wwwroot = 'https://moodle.example';
        foreach ($here as $url) {
            set_config('pushendpoint', $url, 'mod_vimipad');
            $this->assertFalse(push_service::is_enabled(), $url);
        }
    }

    /**
     * Moodle sends a token as well, one that allows to publish. An address in the network
     * around the server without encryption needs the explicit consent of the administrator.
     */
    public function test_address_to_publish_to(): void {
        $this->resetAfterTest();
        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');
        set_config('pushendpoint', 'https://hub.example/hub', 'mod_vimipad');
        $always = ['', 'https://10.0.0.7/hub', 'http://127.0.0.1:3000/hub', 'http://[::1]/hub'];
        $never = ['http://127.0.0.1:1@hub.example/', 'ftp://127.0.0.1/', 'hub', 'http://a b/'];
        foreach ([0, 1] as $allowed) {
            set_config('pushpublishinsecure', $allowed, 'mod_vimipad');
            foreach ([[$always, true], [$never, false], [['http://mercure:3000/hub'], (bool) $allowed]] as [$urls, $good]) {
                foreach ($urls as $url) {
                    set_config('pushpublishurl', $url, 'mod_vimipad');
                    $this->assertSame($good, push_service::is_enabled(), "$allowed $url");
                    $this->assertSame($good, push_service::subscriber_token(7) !== '', "$allowed $url");
                }
            }
        }
        set_config('pushpublishinsecure', 0, 'mod_vimipad');
        set_config('pushpublishurl', 'http://mercure:3000/hub', 'mod_vimipad');
        $this->assertFalse(push_service::publish(7, 1));
        $this->assertDebuggingNotCalled();
    }

    /**
     * The settings page takes no address that push would refuse.
     */
    public function test_setting(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $settings = [];
        foreach (['is_safe_endpoint', 'is_safe_publish_url'] as $check) {
            $issafe = [push_service::class, $check];
            $settings[$check] = new \mod_vimipad\local\push_url_setting("mod_vimipad/$check", 'X', '', $issafe);
        }
        $addresses = [
            '' => ['', ''], 'https://hub.example/hub' => ['', ''], 'http://hub.example/hub' => ['error:pushurl', 'error:pushurl'],
            'http://127.0.0.1/hub' => ['error:pushurl', ''], 'https://a:b@hub.example/' => ['error:pushurl', 'error:pushurl'],
        ];
        foreach ($addresses as $url => $expected) {
            foreach (array_values($settings) as $i => $setting) {
                $message = $expected[$i] ? get_string($expected[$i], 'mod_vimipad') : '';
                $this->assertSame($message, $setting->write_setting($url), $url);
            }
        }
    }

    /**
     * The topic is per-workspace and stable.
     *
     * @return void
     */
    public function test_topic(): void {
        $this->resetAfterTest();
        $this->assertMatchesRegularExpression('~^vimipad/[0-9a-f]{16}/workspace/42$~', push_service::topic(42));
        // Another site that uses the same hub has other topics.
        $here = push_service::topic(42);
        set_config('siteidentifier', 'somewhere else');
        $this->assertNotSame($here, push_service::topic(42));
    }

    /**
     * The subscriber token is a valid JWT scoped to exactly this workspace topic.
     *
     * @return void
     */
    public function test_subscriber_token_is_scoped(): void {
        $this->resetAfterTest();
        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushendpoint', 'https://hub.example/.well-known/mercure', 'mod_vimipad');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');

        $jwt = push_service::subscriber_token(7);
        [$header, $payload] = $this->decode($jwt, 'shared-secret');
        $this->assertSame('HS256', $header['alg']);
        $this->assertSame([push_service::topic(7)], $payload['mercure']['subscribe']);
        $this->assertArrayNotHasKey('publish', $payload['mercure']);
        $this->assertGreaterThan(time(), $payload['exp']);
    }

    /**
     * The publish request targets the publish URL (falling back to the
     * endpoint), carries a publisher-scoped bearer token, and a revision payload.
     *
     * @return void
     */
    public function test_publish_request(): void {
        $this->resetAfterTest();
        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushendpoint', 'https://public.example/.well-known/mercure', 'mod_vimipad');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');

        // With no distinct publish URL, publishing goes to the endpoint.
        $req = push_service::publish_request(7, 99);
        $this->assertSame('https://public.example/.well-known/mercure', $req['url']);
        $this->assertStringStartsWith('Authorization: Bearer ', $req['headers'][0]);
        $token = substr($req['headers'][0], strlen('Authorization: Bearer '));
        [, $payload] = $this->decode($token, 'shared-secret');
        // The token reaches one topic, to publish only; the update is private, so the
        // hub asks every subscriber for a token of its own, and it names the revision only.
        $this->assertSame(['publish' => [push_service::topic(7)]], $payload['mercure']);
        // It is not good for long, goes to nobody who cannot prove who they are, and not further.
        $this->assertLessThanOrEqual(time() + 300, $payload['exp']);
        $this->assertSame([1, 0], [$req['options']['CURLOPT_SSL_VERIFYPEER'], $req['options']['CURLOPT_FOLLOWLOCATION']]);
        parse_str($req['body'], $fields);
        $this->assertSame([
            'topic' => push_service::topic(7),
            'private' => 'on',
            'data' => '{"revision":99}',
        ], $fields);

        // A distinct internal publish URL is used when set.
        set_config('pushpublishurl', 'http://127.0.0.1:3000/.well-known/mercure', 'mod_vimipad');
        $req2 = push_service::publish_request(7, 100);
        $this->assertSame('http://127.0.0.1:3000/.well-known/mercure', $req2['url']);
    }

    /**
     * publish() is a safe no-op when push is disabled (no exception, no attempt).
     *
     * @return void
     */
    public function test_publish_noop_when_disabled(): void {
        $this->resetAfterTest();
        // Must simply return without error.
        push_service::publish(7, 1);
        $this->assertFalse(push_service::is_enabled());
    }

    /**
     * Turn push on.
     *
     * @param string $endpoint The hub.
     * @return void
     */
    private function enable(string $endpoint = 'https://hub.example/.well-known/mercure'): void {
        $this->resetAfterTest();
        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushendpoint', $endpoint, 'mod_vimipad');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');
    }

    /**
     * A subscriber hears of its own map, never of another one, whatever way the
     * two are related.
     *
     * @return void
     */
    public function test_scopes_do_not_overlap(): void {
        $this->enable();
        foreach ([1, 7, 77, 70] as $id) {
            [, $payload] = $this->decode(push_service::subscriber_token($id), 'shared-secret');
            foreach ([1, 7, 77, 70] as $other) {
                parse_str(push_service::publish_request($other, 3)['body'], $fields);
                $this->assertSame($id === $other, in_array($fields['topic'], $payload['mercure']['subscribe'], true));
            }
        }
        $this->assertSame('', push_service::encode_jwt(['mercure' => []], ''));
    }

    /**
     * The token for a map goes only to those who may see the map: a member of the
     * group gets one, a member of another group neither the map nor a token, and
     * without push nobody does.
     *
     * @return void
     */
    public function test_only_readers_get_a_token(): void {
        global $DB;
        $this->enable();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('vimipad', ['course' => $course->id, 'collaborationmode' => 1]);
        $member = $generator->create_and_enrol($course, 'student');
        $stranger = $generator->create_and_enrol($course, 'student');
        $own = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_group(['courseid' => $course->id]);
        groups_add_member($own, $member);
        groups_add_member($other, $stranger);

        $this->setUser($member);
        $state = \mod_vimipad\external\get_workspace::execute($instance->cmid, $own->id);
        [, $payload] = $this->decode($state['collab']['pushtoken'], 'shared-secret');
        $this->assertSame([push_service::topic($state['workspaceid'])], $payload['mercure']['subscribe']);
        $this->assertSame(push_service::topic($state['workspaceid']), $state['collab']['pushtopic']);
        $this->assertStringNotContainsString('shared-secret', json_encode($state));

        $this->setUser($stranger);
        try {
            $foreign = \mod_vimipad\external\get_workspace::execute($instance->cmid, $own->id);
            $this->assertNotSame($state['workspaceid'], $foreign['workspaceid']);
            $this->assertNotSame($state['collab']['pushtopic'], $foreign['collab']['pushtopic']);
        } catch (\moodle_exception $e) {
            $this->assertSame('error:notingroup', $e->errorcode);
        }

        set_config('pushenabled', 0, 'mod_vimipad');
        $this->setUser($member);
        $state = \mod_vimipad\external\get_workspace::execute($instance->cmid, $own->id);
        $this->assertSame(['', ''], [$state['collab']['pushtopic'], $state['collab']['pushtoken']]);
        $this->assertTrue($DB->record_exists('vimipad_workspace', ['id' => $state['workspaceid']]));
    }

    /**
     * A subscription is renewed by whoever may read the map at that moment, and for this map only.
     *
     * @return void
     */
    public function test_renewed_subscription(): void {
        $this->enable();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('vimipad', ['course' => $course->id, 'collaborationmode' => 1]);
        $member = $generator->create_and_enrol($course, 'student');
        $own = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_group(['courseid' => $course->id]);
        $stranger = $generator->create_and_enrol($course, 'student');
        groups_add_member($own, $member);
        groups_add_member($other, $stranger);
        $this->setUser($member);
        $id = (int) \mod_vimipad\external\get_workspace::execute($instance->cmid, $own->id)['workspaceid'];
        $ask = static fn(): array => \core_external\external_api::clean_returnvalue(
            get_push_subscription::execute_returns(),
            get_push_subscription::execute($instance->cmid, $id)
        );

        $answer = $ask();
        $this->assertSame([1, push_service::topic($id)], [$answer['pushenabled'], $answer['pushtopic']]);
        $this->assertSame(get_config('mod_vimipad', 'pushendpoint'), $answer['pushendpoint']);
        [, $payload] = $this->decode($answer['pushtoken'], 'shared-secret');
        $this->assertSame(['subscribe' => [push_service::topic($id)]], $payload['mercure']);
        $this->assertGreaterThan(time(), $payload['exp']);

        $refused = [];
        $people = ['stranger' => $stranger, 'member without group' => $member, 'member without course' => $member];
        foreach ($people as $who => $user) {
            if ($who === 'member without group') {
                groups_remove_member($own, $member);
            } else if ($who === 'member without course') {
                groups_add_member($own, $member);
                enrol_get_plugin('manual')->unenrol_user(
                    current(array_filter(enrol_get_instances($course->id, true), static fn($way) => $way->enrol === 'manual')),
                    $member->id
                );
            }
            $this->setUser($user);
            try {
                $ask();
            } catch (\moodle_exception $e) {
                $refused[] = $who;
            }
        }
        $this->assertSame(['stranger', 'member without group', 'member without course'], $refused);

        // Without a hub there is an answer, but nothing in it.
        $this->setAdminUser();
        set_config('pushenabled', 0, 'mod_vimipad');
        $this->assertSame(['pushenabled' => 0, 'pushendpoint' => '', 'pushtopic' => '', 'pushtoken' => ''], $ask());
    }

    /**
     * An edit counts whether or not the hub answers: an accepted update, a refusing
     * hub and one out of reach leave the same revision, within the time limit.
     *
     * @return void
     */
    public function test_an_edit_does_not_wait_for_the_hub(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $this->enable();
        $instance = $this->getDataGenerator()->create_module(
            'vimipad',
            ['course' => $this->getDataGenerator()->create_course()->id, 'collaborationmode' => 2]
        );
        $wsid = (int) $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $instance->id, 'userid' => null, 'groupid' => null, 'currentrevision' => 0, 'locked' => 0,
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $service = new operation_service();
        $edit = static fn(int $revision): array =>
            $service->apply($wsid, $revision, 'node_create', ['type' => 'concept', 'label' => 'n' . $revision], 2);

        \curl::mock_response('urn:uuid:1');
        $this->assertSame(1, $edit(0)['revision']);
        $this->assertDebuggingNotCalled();
        \curl::mock_response('Unauthorized');
        $this->assertSame(2, $edit(1)['revision']);

        // Nothing listens there; the address is not worth waiting for.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        set_config('pushpublishurl', 'http://127.0.0.1:9/hub', 'mod_vimipad');
        $start = microtime(true);
        $this->assertSame(3, $edit(2)['revision']);
        $this->assertLessThan(5, microtime(true) - $start);
        $message = $this->getDebuggingMessages()[0]->message ?? '';
        $this->assertStringContainsString('push publish failed', $message);
        $this->assertStringNotContainsString('shared-secret', $message);
        $this->resetDebugging();
        $this->assertSame(3, $DB->count_records('vimipad_node', ['workspaceid' => $wsid]));
    }
}
