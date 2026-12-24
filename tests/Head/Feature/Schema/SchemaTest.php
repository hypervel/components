<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Feature\Schema;

use BadMethodCallException;
use DateTimeImmutable;
use Hypervel\Head\Enums\OfferAvailability;
use Hypervel\Head\Exceptions\InvalidSchema;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\Facades\Schema;
use Hypervel\Head\HeadBuilder;
use Hypervel\Head\HeadData;
use Hypervel\Head\Rendering\ResolvedHead;
use Hypervel\Head\Schema\Article;
use Hypervel\Head\Schema\GenericSchemaObject;
use Hypervel\Head\Schema\Person;
use Hypervel\Head\Schema\SchemaObject;
use Hypervel\Head\Schema\SchemaReference;
use Hypervel\Head\TagRegistry;
use Hypervel\Head\Tags\Schemas;
use Hypervel\Tests\Head\Fixtures\JobPosting;
use Hypervel\Tests\Head\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;

use function spl_object_id;
use function substr_count;

class SchemaTest extends TestCase
{
    use VerifiesDoubles;

    public function testRendersBuiltInSchemaObjectsAsJsonLd(): void
    {
        Head::schema(
            Schema::article()
                ->headline('Introducing Hypervel Head')
                ->description('A fluent API for the document head.')
                ->author(Schema::person()->name('Taylor Otwell'))
                ->publishedAt('2026-05-13')
                ->modifiedAt('2026-05-14')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('<script type="application/ld+json">', $html);
        $this->assertStringContainsString('"@context":"https://schema.org"', $html);
        $this->assertStringContainsString('"@type":"Article"', $html);
        $this->assertStringContainsString('"description":"A fluent API for the document head."', $html);
        $this->assertStringContainsString('"@type":"Person"', $html);
        $this->assertStringContainsString('"datePublished":"2026-05-13"', $html);
        $this->assertStringContainsString('"dateModified":"2026-05-14"', $html);
    }

    public function testEscapesHtmlSensitiveCharactersInJsonLdToPreventScriptBreakout(): void
    {
        Head::schema(
            Schema::article()->headline('</script><script>alert(1)</script>')
        );

        $html = Head::toHtml();
        $this->assertStringNotContainsString('</script><script>alert(1)</script>', $html);
        $this->assertStringContainsString('\u003C/script\u003E\u003Cscript\u003Ealert(1)\u003C/script\u003E', $html);
    }

    public function testResolvesFactoryMethodsForClassesWhoseSchemaTypeDiffersFromTheClassName(): void
    {
        Head::schema(
            Schema::breadcrumbs()
                ->item('Home', 'https://example.com')
                ->item('Shop', 'https://example.com/shop')
        )->schema(
            Schema::faq()->question('What is Hypervel Head?', 'A fluent API for managing the document head.')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"BreadcrumbList"', $html);
        $this->assertStringContainsString('"itemListElement"', $html);
        $this->assertStringContainsString('"item":"https://example.com/shop"', $html);
        $this->assertStringContainsString('"@type":"FAQPage"', $html);
        $this->assertStringContainsString('"@type":"Question"', $html);
        $this->assertStringContainsString('"@type":"Answer"', $html);
    }

    public function testHandlesNumericBreadcrumbNamesInBulkItems(): void
    {
        Head::schema(
            Schema::breadcrumbs()->items([
                '1984' => 'https://example.com/books/1984',
            ])
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"BreadcrumbList"', $html);
        $this->assertStringContainsString('"position":1,"name":"1984"', $html);
        $this->assertStringContainsString('"item":"https://example.com/books/1984"', $html);
    }

    public function testSetsBreadcrumbItemsInBulkWithSequentialPositions(): void
    {
        Head::schema(
            Schema::breadcrumbs()
                ->item('Home', 'https://example.com')
                ->items([
                    'Shop' => 'https://example.com/shop',
                    'Shoes' => 'https://example.com/shop/shoes',
                ])
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"BreadcrumbList"', $html);
        $this->assertStringContainsString('"position":1,"name":"Home"', $html);
        $this->assertStringContainsString('"position":2,"name":"Shop"', $html);
        $this->assertStringContainsString('"position":3,"name":"Shoes"', $html);
        $this->assertStringContainsString('"item":"https://example.com/shop/shoes"', $html);
    }

    public function testSetsFaqQuestionsInBulk(): void
    {
        Head::schema(
            Schema::faq()->questions([
                'What is Hypervel Head?' => 'A fluent API for managing the document head.',
                'Is it free?' => 'Yes, it is open source.',
            ])
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"FAQPage"', $html);
        $this->assertStringContainsString('"name":"What is Hypervel Head?"', $html);
        $this->assertStringContainsString('"name":"Is it free?"', $html);
        $this->assertStringContainsString('"text":"Yes, it is open source."', $html);
    }

    public function testHandlesNumericFaqQuestionNamesInBulkQuestions(): void
    {
        Head::schema(
            Schema::faq()->questions([
                '1984' => 'A novel by George Orwell.',
            ])
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"FAQPage"', $html);
        $this->assertStringContainsString('"name":"1984"', $html);
        $this->assertStringContainsString('"text":"A novel by George Orwell."', $html);
    }

    public function testSetsPersonImageSameAsAndIdentifierProperties(): void
    {
        Head::schema(
            Schema::person()
                ->name('Taylor Otwell')
                ->url('https://example.com/taylor')
                ->image('https://example.com/taylor.jpg')
                ->sameAs('https://twitter.com/taylorotwell', 'https://github.com/taylorotwell')
                ->identifier('taylorotwell')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"Person"', $html);
        $this->assertStringContainsString('"image":"https://example.com/taylor.jpg"', $html);
        $this->assertStringContainsString('"sameAs":["https://twitter.com/taylorotwell","https://github.com/taylorotwell"]', $html);
        $this->assertStringContainsString('"identifier":"taylorotwell"', $html);
    }

    public function testKeepsASingleSameAsUrlAStringAndAcceptsAPropertyValueIdentifier(): void
    {
        $person = Schema::person()
            ->sameAs('https://steamcommunity.com/id/example')
            ->identifier(
                Schema::make('PropertyValue')
                    ->propertyID('steamId')
                    ->value('76561198000000000')
            );

        $this->assertSame([
            '@type' => 'Person',
            'sameAs' => 'https://steamcommunity.com/id/example',
            'identifier' => [
                '@type' => 'PropertyValue',
                'propertyID' => 'steamId',
                'value' => '76561198000000000',
            ],
        ], $person->toArray());
    }

    public function testAcceptsSameAsUrlsAsAnArrayOrAMixOfArraysAndStrings(): void
    {
        $this->assertSame([
            '@type' => 'Person',
            'sameAs' => ['https://x.com/taylorotwell', 'https://github.com/taylorotwell'],
        ], Schema::person()->sameAs(['https://x.com/taylorotwell', 'https://github.com/taylorotwell'])->toArray());

        $this->assertSame([
            '@type' => 'Organization',
            'sameAs' => ['https://x.com/hypervelphp', 'https://github.com/hypervel'],
        ], Schema::organization()->sameAs(['https://x.com/hypervelphp'], 'https://github.com/hypervel')->toArray());

        $this->assertSame([
            '@type' => 'Organization',
            'sameAs' => 'https://x.com/hypervelphp',
        ], Schema::organization()->sameAs(['https://x.com/hypervelphp'])->toArray());
    }

    #[TestWith([['github' => 'https://github.com/hypervel'], 'https://github.com/hypervel'])]
    #[TestWith([['x' => 'https://x.com/hypervelphp', 'github' => 'https://github.com/hypervel'], ['https://x.com/hypervelphp', 'https://github.com/hypervel']])]
    public function testAcceptsSameAsUrlsKeyedByName(array $urls, array|string $expected): void
    {
        $this->assertSame($expected, Schema::organization()->sameAs($urls)->toArray()['sameAs']);
        $this->assertSame($expected, Schema::organization()->sameAs(...$urls)->toArray()['sameAs']);
    }

    public function testOmitsSameAsWhenNoUrlsAreGiven(): void
    {
        $this->assertSame([
            '@type' => 'Person',
            'name' => 'Taylor Otwell',
        ], Schema::person()->name('Taylor Otwell')->sameAs()->sameAs([])->toArray());
    }

    public function testAcceptsAnImageObjectLogoSoTheOrganizationLogoMayCarryItsDimensions(): void
    {
        $organization = Schema::organization()
            ->name('Hypervel')
            ->sameAs('https://twitter.com/hypervelphp')
            ->logo(
                Schema::imageObject()
                    ->url('https://example.com/logo.png')
                    ->width(600)
                    ->height(60)
            );

        $this->assertSame([
            '@type' => 'Organization',
            'name' => 'Hypervel',
            'sameAs' => 'https://twitter.com/hypervelphp',
            'logo' => [
                '@type' => 'ImageObject',
                'url' => 'https://example.com/logo.png',
                'width' => 600,
                'height' => 60,
            ],
        ], $organization->toArray());
    }

    public function testAddsExtraPropertiesToAFaqQuestion(): void
    {
        Head::schema(
            Schema::faq()->question('What is Hypervel Head?', 'A fluent API for managing the document head.', [
                'url' => 'https://example.com/faq#what-is-hypervel-head',
                'datePublished' => '2026-05-13',
                'inLanguage' => 'en-US',
                'answerCount' => 1,
            ])
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"Question"', $html);
        $this->assertStringContainsString('"url":"https://example.com/faq#what-is-hypervel-head"', $html);
        $this->assertStringContainsString('"datePublished":"2026-05-13"', $html);
        $this->assertStringContainsString('"inLanguage":"en-US"', $html);
        $this->assertStringContainsString('"answerCount":1', $html);
        $this->assertStringContainsString('"acceptedAnswer":{"@type":"Answer","text":"A fluent API for managing the document head."}', $html);
    }

    public function testAcceptsAnAnswerSchemaObjectSoTheAnswerMayCarryItsOwnProperties(): void
    {
        $faq = Schema::faq()->question(
            'What is Hypervel Head?',
            Schema::make('Answer')
                ->text('A fluent API for managing the document head.')
                ->date('dateModified', new DateTimeImmutable('2026-05-13T10:00:00+00:00'))
        );

        $this->assertSame([
            '@type' => 'Answer',
            'text' => 'A fluent API for managing the document head.',
            'dateModified' => '2026-05-13T10:00:00+00:00',
        ], $faq->toArray()['mainEntity'][0]['acceptedAnswer']);
    }

    public function testSnapshotsAnAnswerSchemaObjectWhenTheQuestionIsAdded(): void
    {
        $answer = Schema::make('Answer')->text('Original answer.');

        $faq = Schema::faq()->question('First?', $answer);
        $answer->text('Changed answer.');
        $faq->question('Second?', 'Another answer.');

        $this->assertSame('Original answer.', $faq->toArray()['mainEntity'][0]['acceptedAnswer']['text']);
    }

    public function testCoercesDatesInExtraFaqQuestionProperties(): void
    {
        $faq = Schema::faq()->question('When?', 'Now.', [
            'datePublished' => new DateTimeImmutable('2026-05-13T10:00:00+00:00'),
        ]);

        $this->assertSame('2026-05-13T10:00:00+00:00', $faq->toArray()['mainEntity'][0]['datePublished']);
    }

    public function testRegistersCustomSchemaTypesAsFirstClassFactoryMethods(): void
    {
        Schema::register(JobPosting::class);

        Head::schema(
            Schema::jobPosting()
                ->title('Senior Hypervel Developer')
                ->datePosted('2026-05-13')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"JobPosting"', $html);
        $this->assertStringContainsString('"title":"Senior Hypervel Developer"', $html);
        $this->assertStringContainsString('"datePosted":"2026-05-13"', $html);
    }

    public function testSetsOfferAvailabilityFromSchemaOrgEnumValues(): void
    {
        Head::schema(
            Schema::product()
                ->name('Desk')
                ->brand(Schema::brand()->name('Acme'))
                ->offers(
                    Schema::offer()
                        ->price(125)
                        ->currency('USD')
                        ->availability(OfferAvailability::InStock)
                )
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"brand":{"@type":"Brand","name":"Acme"}', $html);
        $this->assertStringContainsString('"priceCurrency":"USD"', $html);
        $this->assertStringContainsString('"availability":"https://schema.org/InStock"', $html);
    }

    public function testIncludesAllSchemaOrgItemAvailabilityValues(): void
    {
        $this->assertSame('https://schema.org/MadeToOrder', OfferAvailability::MadeToOrder->url());
        $this->assertSame('https://schema.org/Reserved', OfferAvailability::Reserved->url());
    }

    public function testThrowsWhenAMagicSchemaPropertySetterReceivesMultipleArguments(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Magic schema property setters accept a single value, and [' . GenericSchemaObject::class . '] does not define a [name] method.');
        Schema::make('videoObject')->name('Introducing Hypervel Head', 'https://example.com/video');
    }

    public function testMakesSchemaObjectsDirectlyFromClassNamesWithoutRegistration(): void
    {
        Head::schema(
            Schema::make(JobPosting::class)
                ->title('Senior Hypervel Developer')
                ->datePosted('2026-05-13')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"JobPosting"', $html);
        $this->assertStringContainsString('"title":"Senior Hypervel Developer"', $html);
    }

    public function testConditionallySetsSchemaPropertiesWithWhenAndUnless(): void
    {
        Head::schema(
            Schema::article()
                ->headline('Introducing Hypervel Head')
                ->when('2026-05-14', fn (Article $schema, string $date): Article => $schema->modifiedAt($date))
                ->when(null, fn (Article $schema): Article => $schema->publishedAt('2026-05-13'))
                ->unless(false, fn (Article $schema): Article => $schema->description('A fluent API for the document head.'))
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"dateModified":"2026-05-14"', $html);
        $this->assertStringContainsString('"description":"A fluent API for the document head."', $html);
        $this->assertStringNotContainsString('"datePublished"', $html);
        $this->assertStringNotContainsString('"when"', $html);
        $this->assertStringNotContainsString('"unless"', $html);
    }

    public function testSkipsNullSchemaPropertyValues(): void
    {
        Head::schema(
            Schema::article()
                ->headline('Introducing Hypervel Head')
                ->set('description', null)
        )->schema(
            Schema::make('videoObject')
                ->name('Introducing Hypervel Head')
                ->uploadDate(null)
                ->embedUrl(value: null)
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"headline":"Introducing Hypervel Head"', $html);
        $this->assertStringNotContainsString('"description"', $html);
        $this->assertStringNotContainsString('"uploadDate"', $html);
        $this->assertStringNotContainsString('"embedUrl"', $html);
    }

    public function testSetsMagicSchemaPropertiesCalledWithoutAValueToTrue(): void
    {
        Head::schema(
            Schema::make('videoObject')
                ->name('Introducing Hypervel Head')
                ->isFamilyFriendly()
        );

        $this->assertStringContainsString('"isFamilyFriendly":true', Head::toHtml());
    }

    public function testSetsProductIdentifiers(): void
    {
        Head::schema(
            Schema::product()
                ->name('Smart Speaker')
                ->category('Electronics > Audio')
                ->mpn('SPK-2026-X')
                ->gtin('https://id.gs1.org/01/09506000134376')
                ->gtin8('12345670')
                ->gtin12('012345678905')
                ->gtin13('9780201379624')
                ->gtin14('10012345678902')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"category":"Electronics \u003E Audio"', $html);
        $this->assertStringContainsString('"mpn":"SPK-2026-X"', $html);
        $this->assertStringContainsString('"gtin":"https://id.gs1.org/01/09506000134376"', $html);
        $this->assertStringContainsString('"gtin8":"12345670"', $html);
        $this->assertStringContainsString('"gtin12":"012345678905"', $html);
        $this->assertStringContainsString('"gtin13":"9780201379624"', $html);
        $this->assertStringContainsString('"gtin14":"10012345678902"', $html);
    }

    public function testAcceptsASchemaObjectAsTheProductCategory(): void
    {
        $product = Schema::product()->category(Schema::make('CategoryCode')->set('codeValue', '1234'));

        $this->assertSame(['@type' => 'CategoryCode', 'codeValue' => '1234'], $product->toArray()['category']);
    }

    public function testAcceptsMultipleProductCategories(): void
    {
        $product = Schema::product()->category([
            'Electronics > Audio',
            Schema::make('CategoryCode')->set('codeValue', '1234'),
        ]);

        $this->assertSame([
            'Electronics > Audio',
            ['@type' => 'CategoryCode', 'codeValue' => '1234'],
        ], $product->toArray()['category']);
    }

    public function testSetsTheSchemaNodeIdentifier(): void
    {
        $this->assertSame(
            ['@type' => 'Organization', '@id' => 'https://example.com/#organization', 'name' => 'Acme'],
            Schema::organization()->id('https://example.com/#organization')->name('Acme')->toArray(),
        );
    }

    public function testReferencesSchemaNodesByIdentifier(): void
    {
        $this->assertSame(['@id' => '#organization'], Schema::ref('#organization')->toArray());

        $this->assertSame(
            ['@type' => 'FAQPage', 'publisher' => ['@id' => '#organization']],
            Schema::faq()->set('publisher', Schema::ref('#organization'))->toArray(),
        );
    }

    public function testAcceptsReferencesInTypedSchemaSetters(): void
    {
        $this->assertSame(['@id' => '#author'], Schema::article()->author(Schema::ref('#author'))->toArray()['author']);
        $this->assertSame(['@id' => '#brand'], Schema::product()->brand(Schema::ref('#brand'))->toArray()['brand']);
        $this->assertSame(['@id' => '#category'], Schema::product()->category(Schema::ref('#category'))->toArray()['category']);
        $this->assertSame(['@id' => '#organization'], Schema::event()->organizer(Schema::ref('#organization'))->toArray()['organizer']);
        $this->assertSame(['@id' => '#venue'], Schema::event()->location(Schema::ref('#venue'))->toArray()['location']);
        $this->assertSame(
            [['@id' => '#band'], ['@type' => 'Person', 'name' => 'Taylor']],
            Schema::event()->performer([Schema::ref('#band'), Schema::person()->name('Taylor')])->toArray()['performer'],
        );
    }

    #[TestWith(['profilePage', 'mainEntity'])]
    #[TestWith(['organization', 'logo'])]
    #[TestWith(['brand', 'logo'])]
    #[TestWith(['article', 'image'])]
    #[TestWith(['event', 'image'])]
    #[TestWith(['person', 'image'])]
    #[TestWith(['product', 'image'])]
    #[TestWith(['softwareApplication', 'image'])]
    public function testAcceptsReferencesToMainEntitiesImagesAndLogos(string $type, string $property): void
    {
        $this->assertSame(['@id' => '#node'], Schema::make($type)->{$property}(Schema::ref('#node'))->toArray()[$property]);
    }

    public function testAcceptsReferencesAsListItems(): void
    {
        $this->assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'item' => ['@id' => '#one']],
            ['@type' => 'ListItem', 'position' => 2, 'item' => ['@id' => '#two']],
            ['@type' => 'ListItem', 'position' => 3, 'item' => ['@id' => '#three']],
        ], Schema::itemList()->item(Schema::ref('#one'))->items([Schema::ref('#two')])->items(['three' => Schema::ref('#three')])->toArray()['itemListElement']);
    }

    public function testAcceptsJsonLdGraphDocuments(): void
    {
        Head::schema([
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme'],
                ['@type' => 'WebSite', 'publisher' => ['@id' => '#organization']],
            ],
        ]);

        $this->assertStringContainsString('"@graph":[{"@type":"Organization","@id":"#organization","name":"Acme"}', Head::toHtml());
    }

    #[DataProvider('invalidGraphs')]
    public function testRejectsInvalidJsonLdGraphDocuments(mixed $graph, string $message): void
    {
        Head::schema(['@context' => 'https://schema.org', '@graph' => $graph]);

        $this->expectException(InvalidSchema::class);
        $this->expectExceptionMessage($message);
        Head::toHtml();
    }

    /**
     * Supply invalid graph documents and their diagnostics.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidGraphs(): iterable
    {
        yield 'not a list' => [['organization' => ['@type' => 'Organization']], 'JSON-LD @graph must be a list of schema nodes.'];
        yield 'scalar node' => [['#organization'], 'JSON-LD @graph must be a list of schema nodes.'];
        yield 'node context' => [[['@context' => 'https://schema.org', '@type' => 'Organization']], 'JSON-LD @graph nodes may not define their own @context.'];
        yield 'missing type' => [[['@id' => '#organization']], 'JSON-LD schemas must define an @type.'];
        yield 'empty value' => [[['@type' => 'Organization', 'name' => '']], 'JSON-LD schemas may not contain null or empty string values.'];
    }

    public function testKeepsSchemasWithoutAnIdentifierInSeparateJsonLdBlocks(): void
    {
        Head::schema(Schema::webSite()->name('Acme'))->schema(Schema::webPage()->name('Home'));

        $this->assertSame(2, substr_count(Head::toHtml(), '<script type="application/ld+json">'));
    }

    public function testKeepsALoneIdentifiedSchemaInItsOwnJsonLdBlock(): void
    {
        Head::schema(Schema::organization()->id('#organization')->name('Acme'));

        $this->assertSame([
            ['@context' => 'https://schema.org', '@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme'],
        ], Head::toArray()['schemas']);
    }

    public function testCombinesSchemasIntoOneJsonLdGraphOnceAnyOfThemHasAnIdentifier(): void
    {
        Head::schema(Schema::organization()->id('#organization')->name('Acme'))
            ->schema(Schema::faq()->set('publisher', Schema::ref('#organization')))
            ->schema(['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'Acme']);

        $this->assertSame([[
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme'],
                ['@type' => 'FAQPage', 'publisher' => ['@id' => '#organization']],
                ['@type' => 'WebSite', 'name' => 'Acme'],
            ],
        ]], Head::toArray()['schemas']);
        $this->assertSame(1, substr_count(Head::toHtml(), '<script type="application/ld+json">'));
    }

    public function testMergesGraphNodesThatShareAnIdentifierWithLaterPropertiesWinning(): void
    {
        Head::defaults(fn (HeadBuilder $head) => $head
            ->schema(Schema::organization()->id('#organization')->name('Acme')->url('https://acme.test'))
            ->schema(Schema::webSite()->name('Acme')));

        Head::schema(Schema::webPage()->name('Home'))
            ->schema(['@context' => 'https://schema.org', '@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme Inc.'])
            ->schema(Schema::organization()->id('#organization')->logo('https://acme.test/logo.png'));

        $this->assertSame([
            ['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme Inc.', 'url' => 'https://acme.test', 'logo' => 'https://acme.test/logo.png'],
            ['@type' => 'WebSite', 'name' => 'Acme'],
            ['@type' => 'WebPage', 'name' => 'Home'],
        ], Head::toArray()['schemas'][0]['@graph']);
    }

    #[TestWith([['@type' => 'WebSite', 'name' => 'Acme']], 'missing context')]
    #[TestWith([['@context' => 'https://example.com/vocab', '@type' => 'Thing']], 'other context')]
    public function testValidatesEachSchemaTheSameWayWithOrWithoutAnIdentifiedSchemaBesideIt(array $schema): void
    {
        Head::schema(Schema::organization()->id('#organization')->name('Acme'))->schema($schema);

        $this->expectException(InvalidSchema::class);
        $this->expectExceptionMessage('JSON-LD schemas must use the https://schema.org context.');
        Head::toHtml();
    }

    public function testCombinesRawJsonLdGraphDocumentsWithOtherSchemas(): void
    {
        Head::schema([
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme'],
                ['@type' => 'WebSite', 'name' => 'Acme'],
            ],
        ])->schema([
            '@context' => 'https://schema.org',
            '@graph' => [['@type' => 'Organization', '@id' => '#organization', 'url' => 'https://acme.test']],
        ])->schema(Schema::article()->headline('Hello')->author(Schema::ref('#organization')));

        $this->assertSame([[
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme', 'url' => 'https://acme.test'],
                ['@type' => 'WebSite', 'name' => 'Acme'],
                ['@type' => 'Article', 'headline' => 'Hello', 'author' => ['@id' => '#organization']],
            ],
        ]], Head::toArray()['schemas']);
    }

    public function testLeavesMalformedGraphNodesOutOfTheCombinedGraphInProduction(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        Head::schema(['@context' => 'https://schema.org', '@graph' => ['#organization']])
            ->schema(Schema::organization()->id('#organization')->name('Acme'));

        $this->assertSame([[
            '@context' => 'https://schema.org',
            '@graph' => [['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme']],
        ]], Head::toArray()['schemas']);
    }

    #[DataProvider('magicSetterValues')]
    public function testMagicSchemaSettersPreserveSuppliedValues(array $arguments, mixed $expected): void
    {
        $schema = Schema::make('videoObject')->duration(...$arguments);

        $this->assertSame($expected, $schema->toArray()['duration']);
    }

    /**
     * Supply named and falsy magic setter values.
     *
     * @return iterable<string, array{array<int|string, mixed>, mixed}>
     */
    public static function magicSetterValues(): iterable
    {
        yield 'named' => [['value' => 'PT10M'], 'PT10M'];
        yield 'false' => [[false], false];
        yield 'zero' => [[0], 0];
    }

    public function testInfersSchemaTypesFromConcreteClassNames(): void
    {
        Head::schema(new LocalBusiness)->schema(new NewsArticle);

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"LocalBusiness"', $html);
        $this->assertStringContainsString('"@type":"NewsArticle"', $html);
    }

    public function testExplicitTypesBypassTheInferredTypeCache(): void
    {
        $this->assertSame('Article', (new Article)->toArray()['@type']);
        $this->assertSame('NewsArticle', (new Article('NewsArticle'))->toArray()['@type']);
        $this->assertSame('Article', (new Article)->toArray()['@type']);
    }

    public function testNumberedSchemasSurviveAddingSchemaObjects(): void
    {
        $article = Schema::article()->headline('Added');
        $schemas = (new Schemas([spl_object_id($article) => ['@type' => 'Thing', 'name' => 'Numbered']]))->schema($article);

        $rendered = $schemas->toHeadArray(new ResolvedHead(new HeadData, $this->app->make(TagRegistry::class)));

        $this->assertSame(['Numbered', 'Added'], [$rendered[0]['name'], $rendered[1]['headline']]);
    }

    #[DataProvider('invalidSchemas')]
    public function testRejectsInvalidSchemasOutsideProduction(array $schema, string $message): void
    {
        Head::schema($schema);

        $this->expectException(InvalidSchema::class);
        $this->expectExceptionMessage($message);
        Head::toHtml();
    }

    /**
     * Supply invalid schema definitions and their diagnostics.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidSchemas(): iterable
    {
        yield 'context' => [['@context' => 'https://invalid.test', '@type' => 'WebPage'], 'JSON-LD schemas must use the https://schema.org context.'];
        yield 'type' => [['@context' => 'https://schema.org'], 'JSON-LD schemas must define an @type.'];
        yield 'nested null' => [['@context' => 'https://schema.org', '@type' => 'WebPage', 'author' => ['name' => null]], 'JSON-LD schemas may not contain null or empty string values.'];
        yield 'empty string' => [['@context' => 'https://schema.org', '@type' => 'WebPage', 'name' => ''], 'JSON-LD schemas may not contain null or empty string values.'];
    }

    public function testLogsInvalidSchemasAndContinuesRenderingInProduction(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $schema = ['@context' => 'https://schema.org', '@type' => 'WebPage', 'name' => ''];
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('warning')->with(
            'JSON-LD schemas may not contain null or empty string values.',
            ['schema' => $schema],
        );
        $this->app->instance(LoggerInterface::class, $logger);

        Head::schema($schema);

        $this->assertStringContainsString('<script type="application/ld+json">', Head::toHtml());
    }

    #[DataProvider('invalidNestedSchemas')]
    public function testValidatesSchemaObjectsNestedInRawArrays(SchemaObject|SchemaReference $author): void
    {
        Head::schema([
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'author' => [$author],
        ]);

        $this->expectException(InvalidSchema::class);
        $this->expectExceptionMessage('JSON-LD schemas may not contain null or empty string values.');

        Head::toHtml();
    }

    /**
     * Supply nested schema values with an empty property.
     *
     * @return iterable<string, array{SchemaObject|SchemaReference}>
     */
    public static function invalidNestedSchemas(): iterable
    {
        yield 'object' => [(new Person)->name('')];
        yield 'reference' => [new SchemaReference('')];
    }
}

class LocalBusiness extends SchemaObject
{
}

class NewsArticle extends Article
{
}
