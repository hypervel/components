<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Data\Attributes\Hidden;
use Hypervel\Data\Attributes\MapOutputName;
use Hypervel\Data\Data;
use Hypervel\Support\Attributes\Sensitive;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Redactor;
use Hypervel\Support\Stringable as FrameworkString;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonSerializable;
use PHPUnit\Framework\Attributes\TestWith;
use SensitiveParameter;
use SensitiveParameterValue;
use Stringable;

use function array_fill;
use function array_fill_keys;
use function array_keys;

class RedactorTest extends TestCase
{
    public function testCredentialsAndConfiguredFieldsAreRemovedAtEveryDepth(): void
    {
        $redactor = new Redactor(['pin', 'tax_number']);
        $credentials = array_fill_keys([
            'pin', 'taxNumber', 'TAX-number', 'tax.number', 'tax number', 'order[tax.number]', 'app.key',
            'order.pin', 'order[pin]', '_token', 'plainTextToken', 'device_code',
            'client_assertion', 'id_token_hint', 'code_verifier', 'new_password_confirmation', 'password_hash',
            'stripe_api_key', 'change_password', 'awsSecretAccessKey', 'recovery_code', 'session_key', 'backupCodes',
        ], 'private');
        $ordinary = ['shipping' => true, 'tax[number]' => 1, 'order.code' => 'SKU', 'billing_pin' => 42, 'max_tokens' => 5, 'token_type' => 'bearer',
            'password_changed_at' => null, 'public_key' => 'public', 'user_code' => 'device'];
        $form = ['code' => 'coupon', 'signature' => 'signature'];
        $fields = $credentials + $ordinary + $form;
        $this->assertSame([$ordinary + $form], $redactor->oldInput([$fields]));
        $this->assertSame(
            array_fill_keys(array_keys($credentials + $form), Redactor::REDACTED) + $ordinary,
            $redactor->snapshot($credentials + $form + $ordinary, httpInput: true)
        );
        $this->assertSame(
            ['supports_credentials' => false, 'pin' => Redactor::REDACTED, 'tax_number' => Redactor::REDACTED],
            $redactor->snapshot(['supports_credentials' => false, 'pin' => false, 'tax_number' => null])
        );
        $this->assertSame(['_old_input' => ['code' => Redactor::REDACTED]], $redactor->snapshot(['_old_input' => ['code' => 'coupon']]));
    }

    public function testRepeatedNamesRespectFieldScopeAndValueType(): void
    {
        $fields = [
            'settings' => ['code' => 'SKU', 'token' => 'private'],
            '_old_input' => ['code' => 'coupon', 'token' => false],
            'Location' => ['/?code=private', '/?page=2'],
        ];
        $this->assertSame([
            'settings' => ['code' => 'SKU', 'token' => 'REDACTED'],
            '_old_input' => ['code' => 'REDACTED', 'token' => false],
            'Location' => ['/?code=REDACTED', '/?page=2'],
        ], (new Redactor)->fields($fields));
    }

    #[TestWith([['billing.pin']])]
    #[TestWith([['user[pin]']])]
    #[TestWith([[' ']])]
    #[TestWith([['key' => 'pin']])]
    #[TestWith([[false]])]
    public function testBadConfigurationFailsBeforeRecording(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Redactor($fields);
    }

    public function testUrlsPreserveOtherBytesAndRepeatedParameters(): void
    {
        $redactor = new Redactor(['pin']);
        $url = '//u:p@host/user@domain?flag&q=a+b;token=x;y&token=z&user%5Bp%69n%5D=1#sig=xyz&lang=en';
        $safe = '//REDACTED@host/user@domain?flag&q=a+b;token=REDACTED&token=REDACTED&user%5Bp%69n%5D=REDACTED#sig=REDACTED&lang=en';
        $this->assertSame(['other' => $safe], $redactor->snapshot(['other' => $url]));
        $this->assertSame(
            ['Location' => [$safe, '/?code=REDACTED'], 'Mcp-Session-Id' => 'REDACTED'],
            $redactor->fields(['Location' => [$url, '/?code=123'], 'Mcp-Session-Id' => 'private'])
        );
        $this->assertSame('/#/callback?code=REDACTED&pin=REDACTED', $redactor->url('/#/callback?code=abc&pin=123'));
        $this->assertSame('/#flag&token=REDACTED', $redactor->url('/#flag&token=abc?def=1'));
        $this->assertSame('/?token=REDACTED', $redactor->url('/?token=Bearer abc'));
        $this->assertSame(
            'Charge failed for https://REDACTED@host/?api_key=REDACTED after 3 attempts',
            $redactor->snapshot('Charge failed for https://u:p@host/?api_key=abc after 3 attempts')
        );
        $this->assertSame(
            '{"a":"https://a.test/x?token=REDACTED","b":"https://REDACTED@b.test/","c":"keep"}',
            $redactor->snapshot('{"a":"https://a.test/x?token=abc","b":"https://user:secret@b.test/","c":"keep"}')
        );
        $this->assertSame(
            '/?api.key=REDACTED&api+key=REDACTED&api.key[]=REDACTED&order.code=1',
            $redactor->url('/?api.key=a&api+key=b&api.key[]=c&order.code=1')
        );
        $links = ['<https://u:p@host/?page=2>; rel="next", <?token=Bearer abc>; rel="last"'];
        $this->assertSame(
            ['<https://REDACTED@host/?page=2>; rel="next", <?token=REDACTED>; rel="last"'],
            $redactor->headerValues('Link', $links)
        );
        $this->assertSame(
            ['<https://REDACTED@host/>; rel="next", <>; rel="last"'],
            $redactor->headerValues('link', $links, query: false)
        );
        $this->assertSame(
            ['refresh' => '0; url=https://REDACTED@host/?code=REDACTED'],
            $redactor->headers(['Refresh' => '0; url=https://u:p@host/?code=abc'])
        );
        $this->assertSame(['url' => $url], $redactor->oldInput(['url' => $url]));
    }

    public function testRedirectTargetsKeepTheirBoundaries(): void
    {
        $redactor = new Redactor;
        $refresh = ['0; url="https://u:p@host/reset?label=hello world&token=abc"', '0; url="/reset?token=abc'];
        $this->assertSame(
            ['0; url="https://REDACTED@host/reset?label=hello world&token=REDACTED"', '0; url="/reset?token=REDACTED'],
            $redactor->headerValues('Refresh', $refresh)
        );
        $this->assertSame(['0; url="https://REDACTED@host/reset"', '0; url="/reset'], $redactor->headerValues('Refresh', $refresh, query: false));
        $this->assertSame(['/reset'], $redactor->headerValues('X-Original-URL', ['/reset?email=alice'], query: false));
        $this->assertSame(
            '/jobs/5?token=REDACTED failed, see https://REDACTED@host/',
            $redactor->snapshot('/jobs/5?token=abc failed, see https://u:p@host/')
        );
    }

    public function testNestedUrlsCannotHideCredentialsOrConsumeTheNextParameter(): void
    {
        $redactor = new Redactor(['order?number']);
        $this->assertSame(
            'mobile?code=REDACTED&next=https://REDACTED@host/?token=REDACTED&order?number=REDACTED',
            $redactor->query('mobile?code=abc&next=https://u:p@host/?token=abc&order?number=123')
        );
        $this->assertSame(
            '/login?next=//host&token=REDACTED&email=a@b.test',
            $redactor->url('/login?next=//host&token=a@secret&email=a@b.test')
        );
    }

    public function testSnapshotsAreDetachedAndDoNotInvokeSerializersOrResolveLazyValues(): void
    {
        $object = new class implements JsonSerializable, Stringable {
            public bool $called = false;

            public string $computed { get { $this->called = true; return 'private'; } }

            public function __toString(): string
            {
                $this->called = true;
                return 'private';
            }

            public function jsonSerialize(): string
            {
                return (string) $this;
            }
        };
        $lazy = new LazyCollection(function () use ($object) {
            yield (string) $object;
        });
        $row = ['display' => 'public'];
        $redactor = new Redactor;
        $snapshot = $redactor->snapshot([new Collection([&$row, $object]), $lazy]);
        $row['password'] = 'private';
        $this->assertSame([['display' => 'public'], ['called' => false]], $snapshot[0]);
        $this->assertFalse($object->called);
    }

    public function testMarksSurviveInheritanceAndNeverRequireSerializingData(): void
    {
        $redactor = new Redactor;
        $data = new RedactedDetails('private', 'public');
        $this->assertSame(['alias' => 'REDACTED', 'label' => 'public'], $redactor->snapshot($data));
        $this->assertSame('private', $data->alias);
        $data->exceptWhen('label', static fn () => throw new InvalidArgumentException('Unexpected selection'));
        $this->assertSame(RedactedDetails::class, $redactor->snapshot($data));
        $event = new class('private') extends RedactedEvent {
            #[Sensitive]
            public bool $flag = true;
        };
        $this->assertSame(['flag' => 'REDACTED', 'value' => 'REDACTED'], $redactor->properties($event));
        $this->assertSame([], $redactor->properties(new SensitiveParameterValue('private')));
    }

    public function testMarkedWrapperValuesAreNotUnwrapped(): void
    {
        $text = new class('private') extends FrameworkString {
            public function __construct(#[SensitiveParameter] string $value)
            {
                parent::__construct($value);
            }
        };
        $rows = new class(['private']) extends Collection {
            #[Sensitive]
            protected array $items = [];
        };

        $redactor = new Redactor;
        $this->assertSame([$text::class, $rows::class], $redactor->snapshot([$text, $rows]));
        $this->assertSame([], $redactor->oldInput([$text, $rows]));
    }

    public function testCycleDetectionDoesNotSuppressRepeatedSiblings(): void
    {
        $item = (object) ['label' => 'visible'];
        $item->self = $item;
        $redactor = new Redactor;
        $this->assertSame(array_fill(0, 2, ['label' => 'visible', 'self' => 'OMITTED']), $redactor->snapshot([$item, $item]));
        $branch = [];
        $branch[] = &$branch;
        $branch[] = &$branch;
        $snapshot = $redactor->fields(['order_id' => 5, 'rows' => $branch, 'note' => 'not reached']);
        $this->assertSame(5, $snapshot['order_id']);
        $this->assertSame('OMITTED', $snapshot['rows'][1]);
        $this->assertSame('OMITTED', $snapshot['note']);
    }

    public function testDiagnosticsDescribeValuesThatCannotBeFlashedAsJson(): void
    {
        $redactor = new Redactor;
        $values = [INF, -INF, NAN, STDOUT, null, 1.25];
        $this->assertSame(['INF', '-INF', 'NaN', 'resource (stream)', null, 1.25], $redactor->fields($values));
        $this->assertSame([4 => null, 5 => 1.25], $redactor->oldInput($values));
    }
}

class RedactedDetails extends Data
{
    #[Hidden]
    public string $internal = 'private';

    public function __construct(
        #[Sensitive, MapOutputName('display')]
        public string $alias,
        public string $label,
    ) {
    }
}

class RedactedEvent
{
    public function __construct(#[SensitiveParameter] private string $value)
    {
    }
}
