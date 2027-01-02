<?php

declare(strict_types=1);

namespace App\Tests;

/**
 * What every route shows. A new one fails the tests that walk the router until it is written down here.
 * A route that shows something of a type, an object or a file belongs to READING, whatever its method is.
 */
final readonly class EveryRoute
{
    /**
     * What is asked of each with a token. EveryRouteTest knows which of these types, fields and objects are hidden.
     *
     * @var array<string, list<string>>
     */
    public const array READING = [
        'GET search_types' => ['/types', '/types?limit=1', '/types?search=note', '/types?search=ghost', '/types?search=secret', '/types?cursor=ghost'],
        'GET get_type' => ['/types/unit', '/types/note', '/types/ghost'],
        'GET list_objects' => [
            '/objects/note', '/objects/note?limit=1', '/objects/note?limit=1&sort=-number', '/objects/note?select=*,unit{*}', '/objects/note?filter=number<2', '/objects/note?select=secret_text',
            '/objects/note?sort=secret_text', '/objects/note?sort=born_on', '/objects/note?filter=secret_text!=null', '/objects/note?filter=secret_list==1', "/objects/note?filter=born_on>'1971-05-05'",
            '/objects/unit?select=*,note{*}', '/objects/unit?select=ghost{*}', '/objects/ghost',
        ],
        'GET get_object' => [
            self::NOTE, self::NOTE . '?select=*,unit{*}', self::NOTE . '?select=secret_text', self::NOTE . '?select=secret_unit{*}', self::NOTE . '?select=ghost{*}',
            self::HIDDEN, self::DELETED, self::UNIT, self::UNIT . '?select=note{*}', self::UNIT . '?select=ghost{number}', self::GHOST,
        ],
        'GET get_referrers' => [self::UNIT . '/referrers', self::NOTE . '/referrers', self::HIDDEN . '/referrers', self::DELETED . '/referrers', self::GHOST . '/referrers'],
        'GET list_revisions' => [self::NOTE . '/revisions', self::NOTE . '/revisions?limit=1', self::HIDDEN . '/revisions', self::DELETED . '/revisions', self::GHOST . '/revisions'],
        'GET get_revision' => [
            self::NOTE . '/revisions/1', self::NOTE . '/revisions/2?select=*', self::NOTE . '/revisions/2?select=secret_text', self::NOTE . '/revisions/3',
            self::HIDDEN . '/revisions/1', self::DELETED . '/revisions/1', self::GHOST . '/revisions/1',
        ],
        'GET list_audit' => [self::NOTE . '/audit', self::NOTE . '/audit?limit=1', self::HIDDEN . '/audit', self::DELETED . '/audit', self::GHOST . '/audit'],
        'GET list_changes' => ['/changes/unit', '/changes/unit?after=latest', '/changes/note', '/changes/ghost'],
        'GET download_file' => ['/files/note/' . self::SCAN, '/files/note/' . self::SECRET_FILE, '/files/note/' . self::FILE_OF_HIDDEN, '/files/ghost/' . self::SCAN],
        'GET list_failed_objects' => [self::JOB . '/failed_objects', self::JOB . '/failed_objects?limit=1', '/types/unit/migrations/' . self::JOB_ID . '/failed_objects', '/types/note/migrations/' . self::JOB_ID . '/failed_objects', '/types/ghost/migrations/' . self::JOB_ID . '/failed_objects'],
    ];

    /**
     * The writes that take a token, asked one after the other where changing is allowed and creating is not. All others refuse one.
     *
     * @var array<string, list<array{address: string, body: string, status: int}>>
     */
    public const array WRITING_WITH_A_TOKEN = [
        'PUT write_object' => [
            ['address' => self::NOTE, 'body' => '{"number":8,"unit":"' . self::ONE . '","scan":"' . self::SCAN . '","born_on":"1971"}', 'status' => 204],
            ['address' => self::NOTE, 'body' => '{"number":9,"unit":"' . self::ONE . '"}', 'status' => 204],
            ['address' => self::NOTE, 'body' => '{"number":9,"secret_text":"x","secret_unit":null,"nothing":1}', 'status' => 422],
            ['address' => self::NOTE, 'body' => '{"number":9,"scan":"' . self::SECRET_FILE . '"}', 'status' => 422],
            ['address' => self::NOTE, 'body' => '{"number":9,"scan":"' . self::FILE_OF_HIDDEN . '"}', 'status' => 422],
            ['address' => self::NOTE, 'body' => '{"number":0}', 'status' => 422],
            ['address' => self::HIDDEN, 'body' => '{"number":9}', 'status' => 404],
            ['address' => self::DELETED, 'body' => '{"number":9}', 'status' => 404],
            ['address' => self::UNIT, 'body' => '{"name":"b"}', 'status' => 403],
            ['address' => self::GHOST, 'body' => '{"number":9}', 'status' => 404],
        ],
    ];

    /**
     * What the others answer, in the order in which they can be asked one after the other. An answer names what was sent to it
     * and nothing else, except where something is refused because of what is stored.
     *
     * @var array<string, list<array{address: string, body?: string, status: int, answer: string}>>
     */
    public const array WITHOUT_A_TOKEN = [
        'GET health' => [['address' => '/health', 'status' => 200, 'answer' => '{"status":"ok"}']],
        'PUT save_profile' => [['address' => '/profiles/clerk', 'body' => self::PROFILE, 'status' => 201, 'answer' => '{"name":"clerk"}'], ['address' => '/profiles/clerk', 'body' => self::PROFILE, 'status' => 204, 'answer' => '']],
        'GET get_profile' => [['address' => '/profiles/clerk', 'status' => 200, 'answer' => self::PROFILE]],
        'GET list_profiles' => [['address' => '/profiles', 'status' => 200, 'answer' => '{"profiles":[{"name":"clerk","description":"Reads.","changed_by":"anna","changed_at":"%s"}],"next":null}']],
        // Whoever gets here can save a profile that shows every type.
        'GET get_definitions' => [
            ['address' => '/definitions?limit=1', 'status' => 200, 'answer' => '{"types":[{"name":"ghost",%s}],"profiles":[],"next":"types/ghost"}'],
            ['address' => '/definitions?cursor=profiles/aaa', 'status' => 200, 'answer' => '{"types":[],"profiles":[{"name":"clerk","revision":1,"profile":' . self::PROFILE . '}],"next":null}'],
        ],
        'POST plan_definitions' => [[
            'address' => '/definitions/plan',
            'body' => '{"types":{"fresh":' . self::TYPE . '},"profiles":{"clerk":' . self::PROFILE . '}}',
            'status' => 200,
            'answer' => '{"steps":[{"do":"define","type":"fresh"}],"lookups":{"kept":[],"lost":[]},"only_in_the_store":{"types":["ghost","leaflet","note","unit"],"profiles":[]},"findings":[]}',
        ]],
        'POST issue_access_token' => [['address' => '/access-tokens', 'body' => '{"profile":"clerk","actor":"u-17"}', 'status' => 201, 'answer' => '{"token":"%s","ends_at":"%s"}']],
        'DELETE withdraw_access_token' => [['address' => '/access-tokens', 'status' => 204, 'answer' => '']],
        'DELETE delete_profile' => [['address' => '/profiles/clerk', 'status' => 204, 'answer' => '']],
        'POST define_type' => [['address' => '/types', 'body' => self::TYPE, 'status' => 201, 'answer' => '{"name":"fresh"}']],
        'PUT change_lookups' => [['address' => '/types/note/lookups', 'body' => '{"lookups":[]}', 'status' => 204, 'answer' => '']],
        'PUT upload_file' => [['address' => '/files/note/' . self::NEW . '?field=scan', 'body' => '', 'status' => 201, 'answer' => '{"id":"' . self::NEW . '"}']],
        'PUT write_object' => [
            ['address' => '/objects/unit/' . self::NEW, 'body' => '{"name":"b"}', 'status' => 201, 'answer' => '{"id":"' . self::NEW . '"}'],
            ['address' => self::NOTE, 'body' => '{"number":9}', 'status' => 204, 'answer' => ''],
        ],
        'POST write_objects' => [
            ['address' => '/writes', 'body' => '{"writes":[{"put":{"type":"unit","id":"' . self::BATCHED . '","content":{"name":"c"}}},{"delete":{"type":"unit","id":"' . self::NEW . '"}}]}', 'status' => 200, 'answer' => '{"writes":[{"type":"unit","id":"' . self::BATCHED . '","revision":1},{"type":"unit","id":"' . self::NEW . '","revision":2}]}'],
            // Everything that is in the way, as for a deletion alone.
            ['address' => '/writes', 'body' => '{"writes":[{"delete":{"type":"unit","id":"' . self::ONE . '"}}]}', 'status' => 409, 'answer' => '%s"errors":[{"pointer":"\/writes\/0\/delete\/id","type":"ghost","field":"unit","ids":["' . self::ONE . '"],%s'],
        ],
        'POST restore_revision' => [['address' => self::NOTE . '/revisions/2/restore', 'body' => '', 'status' => 200, 'answer' => '{"not_restored":[]}']],
        'DELETE delete_object' => [
            ['address' => '/objects/unit/' . self::NEW, 'status' => 204, 'answer' => ''],
            // Everything that is in the way, because only an application that is trusted gets here.
            ['address' => self::UNIT, 'status' => 409, 'answer' => '%s"errors":[{"type":"ghost","field":"unit","ids":["' . self::ONE . '"],%s'],
        ],
        'PUT change_type' => [['address' => '/types/fresh', 'body' => self::TYPE, 'status' => 204, 'answer' => '']],
        // How many objects do not pass, and which are the first, but none of their values.
        'POST migrate_type' => [
            ['address' => '/types/fresh/migrations', 'body' => self::MIGRATION, 'status' => 200, 'answer' => '{"looked_at":0,"more":false,"passed":0,"failed":0,"emptied":[],"findings":[],"failed_objects":[],"profiles":[]}'],
        ],
        'GET list_migrations' => [['address' => '/types/leaflet/migrations', 'status' => 200, 'answer' => '{"migrations":[{"id":"' . self::JOB_ID . '","state":"blocked",%s}]}']],
        'GET get_migration' => [['address' => self::JOB, 'status' => 200, 'answer' => '{"id":"' . self::JOB_ID . '","state":"blocked","from":"1.0","to":"2.0",%s"objects":1,"copied":0,"failed":1,"emptied":[],"obstacle":"There are objects that do not pass.","profiles":[]}']],
        'DELETE abandon_migration' => [['address' => self::JOB, 'status' => 204, 'answer' => '']],
    ];

    public const string SCAN = '0195c1a2-7b3e-7f10-9c44-000000000071';

    public const string SECRET_FILE = '0195c1a2-7b3e-7f10-9c44-000000000072';

    public const string FILE_OF_HIDDEN = '0195c1a2-7b3e-7f10-9c44-000000000073';

    public const string JOB_ID = '0195c1a2-7b3e-7f10-9c44-0000000000aa';

    private const string JOB = '/types/leaflet/migrations/' . self::JOB_ID;

    private const string ONE = '0195c1a2-7b3e-7f10-9c44-000000000001';

    private const string NEW = '0195c1a2-7b3e-7f10-9c44-000000000009';

    private const string BATCHED = '0195c1a2-7b3e-7f10-9c44-000000000008';

    private const string UNIT = '/objects/unit/' . self::ONE;

    private const string NOTE = '/objects/note/' . self::ONE;

    private const string HIDDEN = '/objects/note/0195c1a2-7b3e-7f10-9c44-000000000003';

    private const string DELETED = '/objects/note/0195c1a2-7b3e-7f10-9c44-000000000004';

    private const string GHOST = '/objects/ghost/' . self::ONE;

    private const string PROFILE = '{"description":"Reads.","types":{"unit":{"classifications":{"public":"show"}}}}';

    private const string MIGRATION = '{"definition":{"name":"fresh","description":"A type.","fields":[{"name":"title","kind":"text","classification":"public","description":"A field."}]},"steps":[{"rename":{"from":"name","to":"title"}}],"dry_run":true}';

    private const string TYPE = '{"name":"fresh","description":"A type.","fields":[{"name":"name","kind":"text","classification":"public","description":"A field."}]}';
}
