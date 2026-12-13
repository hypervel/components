<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support\DataObjectKeyMappingTest;

use AllowDynamicProperties;
use Hypervel\Support\DataObject;
use Hypervel\Support\DataObjects\KeyCase;
use Hypervel\Support\DataObjects\KeyMapper;
use Hypervel\Support\DataObjects\MapKey;
use Hypervel\Support\DataObjects\MapKeys;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class DataObjectKeyMappingTest extends TestCase
{
    public function testClassMappingAppliesToInputAndOutput(): void
    {
        $data = SnakeContact::from([
            'display_name' => 'Taylor',
            'user_id' => 1,
            'meta' => ['camelKey' => true],
        ]);

        $this->assertSame('Taylor', $data->displayName);
        $this->assertSame(1, $data->userID);
        $this->assertSame([
            'display_name' => 'Taylor',
            'user_id' => 1,
            'meta' => ['camelKey' => true],
        ], $data->toArray());
        $this->assertSame('{"display_name":"Taylor","user_id":1,"meta":{"camelKey":true}}', $data->toJson());
    }

    /**
     * @param class-string<DataObject> $class
     */
    #[DataProvider('keyCaseProvider')]
    public function testEveryKeyCaseMapsInputAndOutput(string $class, string $property, string $key): void
    {
        $data = $class::from([$key => 'Taylor']);

        $this->assertSame('Taylor', $data->{$property});
        $this->assertSame([$key => 'Taylor'], $data->toArray());
    }

    public static function keyCaseProvider(): iterable
    {
        yield 'camel' => [CamelKeys::class, 'user_name', 'userName'];
        yield 'kebab' => [KebabKeys::class, 'userName', 'user-name'];
        yield 'lower' => [LowerKeys::class, 'userName', 'username'];
        yield 'snake' => [SnakeKeys::class, 'userName', 'user_name'];
        yield 'studly' => [StudlyKeys::class, 'userName', 'UserName'];
        yield 'upper' => [UpperKeys::class, 'userName', 'USERNAME'];
    }

    public function testInputOnlyMappingKeepsPropertyNamesForOutput(): void
    {
        $data = SnakeInputContact::from(['display_name' => 'Taylor']);

        $this->assertSame(['displayName' => 'Taylor'], $data->toArray());
        $this->assertEquals($data, SnakeInputContact::from($data->toArray()));
    }

    public function testOutputOnlyMappingKeepsPropertyNamesForInput(): void
    {
        $data = SnakeOutputContact::from(['displayName' => 'Taylor']);

        $this->assertSame(['display_name' => 'Taylor'], $data->toArray());
    }

    public function testPropertyKeyCanOverrideOneDirection(): void
    {
        $data = DirectionalKeyContact::from(['uid' => 1, 'display_name' => 'Taylor']);

        $this->assertSame(1, $data->userId);
        $this->assertSame(['user_id' => 1, 'display_name' => 'Taylor'], $data->toArray());
    }

    public function testMappedKeyWinsOverPropertyName(): void
    {
        $data = SnakeInputContact::from(['displayName' => 'Abigail', 'display_name' => 'Taylor']);

        $this->assertSame('Taylor', $data->displayName);
    }

    public function testPropertyNameIsAcceptedWhenMappedKeyIsMissing(): void
    {
        $data = SnakeInputContact::from(['displayName' => 'Taylor']);

        $this->assertSame('Taylor', $data->displayName);
    }

    public function testExplicitNullUnderMappedKeyWinsOverPropertyName(): void
    {
        $data = NullableSnakeContact::from(['nick_name' => null, 'nickName' => 'Taylor']);

        $this->assertNull($data->nickName);
    }

    public function testOmittedMappedPropertiesUseDefaultsAndNull(): void
    {
        $this->assertSame([], SnakeContact::from(['display_name' => 'Taylor', 'user_id' => 1])->meta);
        $this->assertNull(NullableSnakeContact::from([])->nickName);
    }

    public function testMissingMappedValueNamesTheInputKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Cannot create ' . SnakeInputContact::class
            . ': required property [displayName] (input key [display_name]) is missing.',
        );

        SnakeInputContact::from([]);
    }

    public function testInvalidMappedValueNamesTheInputKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Cannot create ' . SnakeContact::class
            . ": property [userID] (input key [user_id]) expects int; received 'one'.",
        );

        SnakeContact::from(['display_name' => 'Taylor', 'user_id' => 'one']);
    }

    public function testNestedDataObjectsUseTheirOwnMapping(): void
    {
        $data = SnakeEnvelope::from([
            'message_id' => 'msg_01',
            'sender_contact' => ['display-name' => 'Taylor'],
            'recipients' => [KebabContact::from(['display-name' => 'Abigail'])],
        ]);

        $this->assertSame('Taylor', $data->senderContact->displayName);
        $this->assertSame([
            'message_id' => 'msg_01',
            'sender_contact' => ['display-name' => 'Taylor'],
            'recipients' => [['display-name' => 'Abigail']],
        ], $data->toArray());
    }

    public function testParentMappingAppliesToChildrenWithoutTheirOwnDeclaration(): void
    {
        $data = InheritingChildContact::from(['display_name' => 'Taylor', 'user_id' => 1]);

        $this->assertSame(['display_name' => 'Taylor', 'user_id' => 1], $data->toArray());
    }

    public function testChildDeclarationReplacesParentMappingAndKeepsPropertyKeys(): void
    {
        $data = OverridingChildContact::from(['display-name' => 'Taylor', 'user_id' => 1]);

        $this->assertSame(['display-name' => 'Taylor', 'user_id' => 1], $data->toArray());
    }

    public function testCustomMapperInstancesCanBeDeclaredInTheAttribute(): void
    {
        $data = PrefixedContact::from(['x_name' => 'Taylor']);

        $this->assertSame(['x_name' => 'Taylor'], $data->toArray());
    }

    public function testMappersReturningAnEmptyKeyAreRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            EmptyKeyContact::class . ' property [name] is mapped to an empty key.',
        );

        EmptyKeyContact::from(['name' => 'Taylor']);
    }

    public function testEmptyPropertyKeysAreRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            EmptyOutputKeyContact::class . ' property [name] is mapped to an empty key.',
        );

        EmptyOutputKeyContact::from(['name' => 'Taylor']);
    }

    public function testReadonlyPropertiesAreMappedForOutput(): void
    {
        $data = ReadonlySnakeEnvelope::from([
            'message_id' => 'msg_01',
            'sender_contact' => ['display-name' => 'Taylor'],
            'retry_count' => 2,
        ]);

        $this->assertSame([
            'message_id' => 'msg_01',
            'sender_contact' => ['display-name' => 'Taylor'],
            'retry_count' => 2,
        ], $data->toArray());
        $this->assertInstanceOf(KebabContact::class, $data->senderContact);
    }

    public function testOutputMappingDoesNotWriteThroughReferencedProperties(): void
    {
        $data = SnakeEnvelope::from([
            'message_id' => 'msg_01',
            'sender_contact' => ['display-name' => 'Taylor'],
            'recipients' => [],
        ]);
        $sender = $data->senderContact;
        $bound = &$data->senderContact;

        $this->assertSame(['display-name' => 'Taylor'], $data->toArray()['sender_contact']);
        $this->assertSame($sender, $data->senderContact);
    }

    public function testOutputMappingIgnoresNonPublicState(): void
    {
        $data = MappedInternalState::from(['display_name' => 'Taylor']);

        $this->assertSame(['display_name' => 'Taylor'], $data->toArray());
    }

    public function testOutputMappingIgnoresPrivateStateInitializedAfterAnEarlierConversion(): void
    {
        MappedLateState::from(['display_name' => 'Abigail'])->toArray();

        $data = MappedLateState::from(['display_name' => 'Taylor']);
        $data->remember('secret');

        $this->assertSame(['display_name' => 'Taylor'], $data->toArray());
    }

    public function testOutputMappingIgnoresDynamicPropertiesAddedAfterAnEarlierConversion(): void
    {
        MappedDynamicState::from(['display_name' => 'Abigail'])->toArray();

        $data = MappedDynamicState::from(['display_name' => 'Taylor']);
        $data->token = 'secret';

        $this->assertSame(['display_name' => 'Taylor'], $data->toArray());
    }

    public function testOutputMappingFollowsTheConstructorOrderOfAChildClass(): void
    {
        $data = ReorderedChild::from(['last_seen' => 5, 'first_name' => 'Taylor']);

        $this->assertSame(['last_seen' => 5, 'first_name' => 'Taylor'], $data->toArray());
    }

    public function testOutputMappingFollowsTheConstructorOrderOfAMutableChildClass(): void
    {
        $data = MutableReorderedChild::from(['last_seen' => 5, 'first_name' => 'Taylor']);

        $this->assertSame(['last_seen' => 5, 'first_name' => 'Taylor'], $data->toArray());
    }

    public function testOutputMappingIgnoresDynamicPropertiesOfAMutableClass(): void
    {
        MutableDynamicState::from(['display_name' => 'Abigail'])->toArray();

        $data = MutableDynamicState::from(['display_name' => 'Taylor']);
        $data->token = 'secret';

        $this->assertSame(['display_name' => 'Taylor'], $data->toArray());
    }

    public function testOutputMappingDoesNotPlaceDynamicPropertiesUnderDeclaredKeys(): void
    {
        $data = MutableReplacedState::from(['display_name' => 'Taylor', 'user_age' => 30]);
        unset($data->userAge);
        $data->token = 'secret';

        $this->assertSame(['display_name' => 'Taylor', 'user_age' => null], @$data->toArray());
    }

    public function testPropertiesCannotShareAnInputKey(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            DuplicateInputContact::class . ' properties [name] and [label] both use input key [name].',
        );

        DuplicateInputContact::from([]);
    }

    public function testMappedKeysCannotUseAnotherPropertysFallbackName(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            FallbackCollisionContact::class . ' properties [displayName] and [label] both use input key [displayName].',
        );

        FallbackCollisionContact::from([]);
    }

    public function testPropertiesCannotShareAnOutputKey(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            DuplicateOutputContact::class . ' properties [name] and [label] both use output key [name].',
        );

        DuplicateOutputContact::from([]);
    }
}

final class PrefixedKeys implements KeyMapper
{
    public function __construct(private readonly string $prefix)
    {
    }

    public function map(string $name): string
    {
        return $this->prefix . $name;
    }
}

final class EmptyKeys implements KeyMapper
{
    public function map(string $name): string
    {
        return '';
    }
}

#[MapKeys(new EmptyKeys)]
final class EmptyKeyContact extends DataObject
{
    public function __construct(public string $name)
    {
    }
}

final class EmptyOutputKeyContact extends DataObject
{
    public function __construct(
        #[MapKey(output: '')]
        public string $name,
    ) {
    }
}

#[MapKeys(KeyCase::Snake)]
final class SnakeContact extends DataObject
{
    public function __construct(
        public string $displayName,
        #[MapKey('user_id')]
        public int $userID,
        public array $meta = [],
    ) {
    }
}

#[MapKeys(KeyCase::Camel)]
final class CamelKeys extends DataObject
{
    public function __construct(public string $user_name)
    {
    }
}

#[MapKeys(KeyCase::Kebab)]
final class KebabKeys extends DataObject
{
    public function __construct(public string $userName)
    {
    }
}

#[MapKeys(KeyCase::Lower)]
final class LowerKeys extends DataObject
{
    public function __construct(public string $userName)
    {
    }
}

#[MapKeys(KeyCase::Snake)]
final class SnakeKeys extends DataObject
{
    public function __construct(public string $userName)
    {
    }
}

#[MapKeys(KeyCase::Studly)]
final class StudlyKeys extends DataObject
{
    public function __construct(public string $userName)
    {
    }
}

#[MapKeys(KeyCase::Upper)]
final class UpperKeys extends DataObject
{
    public function __construct(public string $userName)
    {
    }
}

#[MapKeys(input: KeyCase::Snake)]
final class SnakeInputContact extends DataObject
{
    public function __construct(public string $displayName)
    {
    }
}

#[MapKeys(output: KeyCase::Snake)]
final class SnakeOutputContact extends DataObject
{
    public function __construct(public string $displayName)
    {
    }
}

#[MapKeys(KeyCase::Snake)]
final class DirectionalKeyContact extends DataObject
{
    public function __construct(
        #[MapKey(input: 'uid')]
        public int $userId,
        public string $displayName,
    ) {
    }
}

#[MapKeys(KeyCase::Snake)]
final class NullableSnakeContact extends DataObject
{
    public function __construct(public ?string $nickName)
    {
    }
}

#[MapKeys(KeyCase::Kebab)]
final class KebabContact extends DataObject
{
    public function __construct(public string $displayName)
    {
    }
}

#[MapKeys(KeyCase::Snake)]
final class SnakeEnvelope extends DataObject
{
    public function __construct(
        public string $messageId,
        public KebabContact $senderContact,
        public array $recipients,
    ) {
    }
}

#[MapKeys(KeyCase::Snake)]
final class ReadonlySnakeEnvelope extends DataObject
{
    public function __construct(
        public readonly string $messageId,
        public readonly KebabContact $senderContact,
        public readonly int $retryCount,
    ) {
    }
}

#[MapKeys(KeyCase::Snake)]
class InheritingParentContact extends DataObject
{
    public function __construct(
        public string $displayName,
        #[MapKey('user_id')]
        public int $userID,
    ) {
    }
}

final class InheritingChildContact extends InheritingParentContact
{
}

#[MapKeys(KeyCase::Kebab)]
final class OverridingChildContact extends InheritingParentContact
{
}

#[MapKeys(new PrefixedKeys('x_'))]
final class PrefixedContact extends DataObject
{
    public function __construct(public string $name)
    {
    }
}

final class DuplicateInputContact extends DataObject
{
    public function __construct(
        public string $name,
        #[MapKey('name')]
        public string $label,
    ) {
    }
}

#[MapKeys(KeyCase::Snake)]
final class FallbackCollisionContact extends DataObject
{
    public function __construct(
        public string $displayName,
        #[MapKey('displayName')]
        public string $label,
    ) {
    }
}

final class DuplicateOutputContact extends DataObject
{
    public function __construct(
        public string $name,
        #[MapKey(output: 'name')]
        public string $label,
    ) {
    }
}

#[MapKeys(KeyCase::Snake)]
final class MappedInternalState extends DataObject
{
    protected string $protectedState = 'protected';

    private string $privateState = 'private';

    public function __construct(public readonly string $displayName)
    {
    }
}

#[MapKeys(KeyCase::Snake)]
final class MappedLateState extends DataObject
{
    private string $remembered;

    public function __construct(public readonly string $displayName)
    {
    }

    public function remember(string $value): void
    {
        $this->remembered = $value;
    }
}

#[AllowDynamicProperties]
#[MapKeys(KeyCase::Snake)]
final class MappedDynamicState extends DataObject
{
    public function __construct(public readonly string $displayName)
    {
    }
}

#[MapKeys(KeyCase::Snake)]
class MutableReorderedParent extends DataObject
{
    public function __construct(public string $firstName, public int $lastSeen)
    {
    }
}

final class MutableReorderedChild extends MutableReorderedParent
{
    public function __construct(public int $lastSeen, public string $firstName)
    {
    }
}

#[AllowDynamicProperties]
#[MapKeys(KeyCase::Snake)]
final class MutableDynamicState extends DataObject
{
    public function __construct(public string $displayName)
    {
    }
}

#[AllowDynamicProperties]
#[MapKeys(KeyCase::Snake)]
final class MutableReplacedState extends DataObject
{
    public function __construct(public string $displayName, public ?int $userAge)
    {
    }
}

#[MapKeys(KeyCase::Snake)]
class ReorderedParent extends DataObject
{
    public function __construct(public readonly string $firstName, public readonly int $lastSeen)
    {
    }
}

final class ReorderedChild extends ReorderedParent
{
    public function __construct(public readonly int $lastSeen, public readonly string $firstName)
    {
    }
}
