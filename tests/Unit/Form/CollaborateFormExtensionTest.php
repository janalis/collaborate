<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Unit\Form;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata as PersistenceClassMetadata;
use Doctrine\Persistence\ObjectManager;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\CrudAutocompleteType;
use Janalis\Collaborate\Access\DraftAccessCheckerInterface;
use Janalis\Collaborate\Access\RecordDraftAccessCheckerInterface;
use Janalis\Collaborate\Doctrine\RecordIdentifier;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\DraftLocks;
use Janalis\Collaborate\Draft\DraftSave;
use Janalis\Collaborate\Draft\DraftView;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Draft\JournalStore;
use Janalis\Collaborate\Draft\RecordId;
use Janalis\Collaborate\Form\CollaborateFormExtension;
use Janalis\Collaborate\Form\FormSchemaDescriber;
use Janalis\Collaborate\Form\OfferedChoices;
use Janalis\Collaborate\Gedmo\TranslatableFieldKeyResolver;
use Janalis\Collaborate\Grant;
use Janalis\Collaborate\Hub\Topics;
use Janalis\Collaborate\Identity\SecurityCollaboratorProvider;
use Janalis\Collaborate\Security\Collaborator;
use Janalis\Collaborate\Security\CurrentUserInterface;
use Janalis\Collaborate\Tests\Fixtures\Draft\Account;
use Janalis\Collaborate\Tests\Fixtures\Draft\Article;
use Janalis\Collaborate\Tests\Fixtures\Draft\Membership;
use Janalis\Collaborate\Tests\Fixtures\Draft\PageContext;
use Janalis\Collaborate\Tests\Fixtures\Draft\PositionedEntryType;
use Janalis\Collaborate\Tests\Fixtures\Draft\RichTextType;
use Janalis\Collaborate\Tests\Fixtures\Draft\Tag;
use Janalis\Collaborate\Tests\Fixtures\Form\Album;
use Janalis\Collaborate\Tests\Fixtures\Form\AlbumType;
use Janalis\Collaborate\Tests\Fixtures\Form\Track;
use Janalis\Collaborate\Tests\Fixtures\Form\TrackType;
use Janalis\Collaborate\Tests\Fixtures\TestUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageStorage;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilder;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

/**
 * @phpstan-import-type SignedScope from DraftAccess
 * @phpstan-import-type Options from CollaborateFormExtension
 */
#[CoversClass(CollaborateFormExtension::class)]
#[CoversClass(FormSchemaDescriber::class)]
#[CoversClass(FormDraft::class)]
#[CoversClass(OfferedChoices::class)]
#[UsesClass(RecordIdentifier::class)]
#[UsesClass(DraftAccess::class)]
#[UsesClass(TranslatableFieldKeyResolver::class)]
#[UsesClass(Grant::class)]
#[UsesClass(Topics::class)]
#[UsesClass(SecurityCollaboratorProvider::class)]
#[AllowMockObjectsWithoutExpectations]
#[UsesClass(RecordId::class)]
#[UsesClass(DraftLocks::class)]
#[UsesClass(DraftView::class)]
#[UsesClass(JournalStore::class)]
#[UsesClass(FieldNames::class)]
#[CoversClass(Collaborator::class)]
final class CollaborateFormExtensionTest extends TypeTestCase
{
    private CollaborateFormExtension $extension;
    private Article $article;
    private Request $request;
    private PageContext $page;
    private TestUser $user;
    private bool $granted = true;
    private bool $canEdit = true;
    private bool $canEditRecord = true;
    /** @var list<string|null> */
    private array $recordIdentities = [];
    /** @var array<string, list<string>> what the edited record's draft saved for its plain lists */
    private array $listKeys = [];
    /** @var array<string, array<array-key, string>> the keys the edited record's draft gave its collections' entries, by record id */
    private array $aliases = [];
    private DraftSave&MockObject $save;
    /** @var \Closure(bool, ?ImportMapConfigReader=, ?LoggerInterface=, Options=, bool=, RecordIdentifier=, ?DraftAccess=, bool=, bool=): CollaborateFormExtension */
    private \Closure $extensionFactory;
    private ImportMapConfigReader $importMap;
    /** @var list<string> */
    private array $importMapFiles = [];

    protected function setUp(): void
    {
        $this->article = new Article();
        $this->article->title = 'Title';
        $this->request = Request::create('/admin/article/new');
        $this->request->setLocale('en');
        $requests = new RequestStack();
        $requests->push($this->request);
        $this->page = new PageContext($requests, $this->article);
        $this->user = new TestUser(7, 'alice', ['ROLE_ADMIN'], 'Alice');
        $security = $this->createStub(CurrentUserInterface::class);
        $security->method('getUser')->willReturnCallback(fn(): UserInterface => $this->user);
        $security
            ->method('isGranted')
            ->willReturnCallback(fn(mixed $role): bool => $this->granted && 'ROLE_EDITOR' === $role);
        $checker = $this->createStub(RecordDraftAccessCheckerInterface::class);
        $checker->method('canEdit')->willReturnCallback(fn(): bool => $this->canEdit);
        $checker
            ->method('canEditRecord')
            ->willReturnCallback(function (
                UserInterface $user,
                string $permission,
                string $entityClass,
                ?string $identity,
            ): bool {
                $this->recordIdentities[] = $identity;
                return $this->canEditRecord;
            });
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn(
            string $route,
            array $parameters,
        ): string => 'collaborate_draft' === $route && \is_string($parameters['action'] ?? null)
            ? '/admin/collaborate/' . $parameters['action']
            : '/elsewhere');
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturnCallback(static fn(string $id): CsrfToken => new CsrfToken(
            $id,
            $id . '-token',
        ));
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(
            string $id,
            array $parameters = [],
            ?string $domain = null,
        ): string => 'collaborate' === $domain ? '[' . $id . ']' : 'not in the collaborate domain');
        $journal = $this->createStub(DraftJournal::class);
        $journal->method('aliases')->willReturnCallback(fn(): array => $this->aliases);
        $journal->method('listKeys')->willReturnCallback(fn(): array => $this->listKeys);
        $this->save = $this->createMock(DraftSave::class);
        $this->importMap = $this->importMap(['ckeditor5' => ['version' => '49.1.0']]);
        $this->extensionFactory = /** @param Options $options */ function (
            bool $enabled,
            ?ImportMapConfigReader $importMap = null,
            ?LoggerInterface $logger = null,
            array $options = [],
            bool $context = true,
            RecordIdentifier $identifier = new RecordIdentifier(),
            ?DraftAccess $access = null,
            bool $importMapped = true,
            bool $defaults = true,
        ) use ($journal, $requests, $security, $checker, $urls, $csrf, $translator): CollaborateFormExtension {
            $access ??= $this->access($enabled);
            $options += $defaults
                ? [
                    'rich_text' => ['block_prefixes' => ['rich_text'], 'schema_option' => 'compact'],
                    'replay' => ['connected' => 20, 'disconnected' => 4, 'join_retry' => 10, 'next_editor_grace' => 7],
                    'label_length' => 120,
                ] : [];

            return new CollaborateFormExtension(
                $access,
                $journal,
                new FormDraft(
                    $access,
                    $this->save,
                    new SecurityCollaboratorProvider(),
                    $urls,
                    $csrf,
                    $translator,
                    $logger ?? new NullLogger(),
                    $options,
                ),
                $context ? $this->page : null,
                $requests,
                $security,
                new SecurityCollaboratorProvider(),
                $checker,
                $identifier,
                new TranslatableFieldKeyResolver($requests, 'en'),
                $importMapped ? $importMap ?? $this->importMap : null,
                'ROLE_EDITOR',
                $options,
            );
        };
        $this->extension = ($this->extensionFactory)(true);
        parent::setUp();
    }

    private function access(bool $enabled = true, int $maxRequestBytes = 2_097_152): DraftAccess
    {
        $checker = $this->createStub(DraftAccessCheckerInterface::class);
        $checker->method('canEdit')->willReturn(true);

        return new DraftAccess(
            'secret',
            $enabled,
            new Topics(),
            new SecurityCollaboratorProvider(),
            $checker,
            maxRequestBytes: $maxRequestBytes,
        );
    }

    /** Rebuilds the form factory around the current extension. */
    private function rebuild(): void
    {
        $this->factory = Forms::createFormFactoryBuilder()
            ->addExtensions($this->getExtensions())
            ->addTypeExtensions($this->getTypeExtensions())
            ->addTypes($this->getTypes())
            ->getFormFactory();
    }

    protected function getTypeExtensions(): array
    {
        return [$this->extension];
    }

    protected function getTypes(): array
    {
        return [new PositionedEntryType(), new RichTextType(), new TrackType(), new AlbumType()];
    }

    /** @return array{grant: string, url: string, csrf: string, invitation: string, editUrl: string, isNew: bool, messages: array<string, string>, config: array<string, int>} */
    private function configuration(FormView $view): array
    {
        $attributes = self::vars($view, 'attr');

        /** @var array{grant: string, url: string, csrf: string, invitation: string, editUrl: string, isNew: bool, messages: array<string, string>, config: array<string, int>} $configuration */
        $configuration = json_decode((string) $attributes['data-collaborate'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($configuration);

        return $configuration;
    }

    /** @return array<array-key, mixed> A view's attributes: Symfony defaults them to an array. */
    private static function vars(FormView $view, string $name): array
    {
        self::assertIsArray($view->vars[$name]);

        return $view->vars[$name];
    }

    /** @return SignedScope */
    private function scope(FormView $view): array
    {
        return $this->access()->verify($this->configuration($view)['grant'], $this->user, time());
    }

    /** @param array<string, mixed> $bodyOptions */
    private function form(array $bodyOptions = []): FormInterface
    {
        return $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('title', TextType::class)
            ->add('body', RichTextType::class, $bodyOptions)
            ->add('privateToken', HiddenType::class, ['mapped' => false])
            ->add('password', PasswordType::class, ['mapped' => false])
            ->getForm();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->importMapFiles);
        parent::tearDown();
    }

    /** @param array<string, array<string, string>> $entries */
    private function importMap(array $entries): ImportMapConfigReader
    {
        $path = tempnam(sys_get_temp_dir(), 'importmap');
        self::assertIsString($path);
        $this->importMapFiles[] = $path;
        file_put_contents($path, '<?php return ' . var_export($entries, true) . ';');

        return new ImportMapConfigReader($path, new RemotePackageStorage(sys_get_temp_dir()));
    }

    public function testRecordPolicyCanRefuseAFormAllowedByClassPolicy(): void
    {
        $this->canEditRecord = false;
        self::assertArrayNotHasKey('data-collaborate', self::vars($this->form()->createView(), 'attr'));
    }

    public function testSubmittedKeysDoNotReorderOrdinaryFormChildren(): void
    {
        $form = $this->form();
        $children = array_keys($form->all());
        $form->submit(['body' => 'Body', 'title' => 'Title']);
        self::assertSame($children, array_keys($form->all()));
    }

    public function testEditFormChecksThePersistedRecordIdentity(): void
    {
        $this->page->page = PageContext::EDIT;
        $this->page->id = 'record-42';
        self::assertArrayHasKey('data-collaborate', self::vars($this->form()->createView(), 'attr'));
        self::assertNotEmpty($this->recordIdentities);
        self::assertSame(['record-42'], array_values(array_unique($this->recordIdentities)));
    }

    public function testEditorSchemaRequiresAPinnedCkeditor(): void
    {
        $this->extension = ($this->extensionFactory)(true, $this->importMap([]));
        $this->rebuild();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'Set collaborate.drafts.rich_text.ckeditor_version, or pin a ckeditor5 version in importmap.php.',
        );
        $this->form()->createView();
    }

    public function testAConfiguredCkeditorVersionNeedsNoImportMap(): void
    {
        $this->extension = ($this->extensionFactory)(true, $this->importMap([]), null, [
            'rich_text' => ['block_prefixes' => ['rich_text'], 'ckeditor_version' => '48.0.0'],
        ]);
        /** @var FormSchemaDescriber $describer */
        $describer = new \ReflectionProperty(CollaborateFormExtension::class, 'schema')->getValue($this->extension);
        self::assertSame(
            '48.0.0',
            new \ReflectionProperty(FormSchemaDescriber::class, 'editorVersion')->getValue($describer),
        );
        $this->rebuild();

        $fields = $this->scope($this->form(['compact' => true])->createView())['fields'];

        // Without a schema option every editor is the full build.
        self::assertSame('ckeditor5-48.0.0:collaborate-2:rich:full', $fields['en:Article[body]']['schema'] ?? null);
        // The configured version prevails over the import map's, and needs no import map at all.
        foreach ([null, false] as $importMapped) {
            $this->extension = ($this->extensionFactory)(
                true,
                null,
                null,
                [
                    'rich_text' => ['block_prefixes' => ['rich_text'], 'ckeditor_version' => '48.0.0'],
                ],
                true,
                new RecordIdentifier(),
                null,
                null === $importMapped,
            );
            $this->rebuild();
            self::assertSame(
                'ckeditor5-48.0.0:collaborate-2:text:full',
                $this->scope($this->form()->createView())['fields']['en:Article[title]']['schema'] ?? null,
            );
        }
    }

    public function testWithoutAnImportMapTheCkeditorVersionMustBeConfigured(): void
    {
        $this->extension = ($this->extensionFactory)(true, null, null, [], true, new RecordIdentifier(), null, false);
        $this->rebuild();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Set collaborate.drafts.rich_text.ckeditor_version');
        $this->form()->createView();
    }

    public function testCapabilityContainsOnlyEditableFieldsAndKeepsTheExistingEditor(): void
    {
        $view = $this->form()->createView();
        $configuration = $this->configuration($view);
        $scope = $this->scope($view);
        self::assertSame(Article::class, $scope['entity']);
        self::assertSame(DraftAccessCheckerInterface::CREATE, $scope['permission']);
        self::assertSame('rich', $scope['fields']['en:Article[body]']['type']);
        self::assertSame(
            'ckeditor5-49.1.0:collaborate-2:rich:full',
            $scope['fields']['en:Article[body]']['schema'] ?? null,
        );
        self::assertSame(
            'ckeditor5-49.1.0:collaborate-2:text:full',
            $scope['fields']['en:Article[title]']['schema'] ?? null,
        );
        self::assertSame('Article[body]', $scope['fields']['en:Article[body]']['formName'] ?? null);
        self::assertSame(
            ['type' => 'value', 'initial' => 'wysiwyg', 'formName' => 'Article[body][__mode__]'],
            $scope['fields']['en:Article[body][__mode__]'],
        );
        self::assertArrayNotHasKey('Article[privateToken]', $scope['fields']);
        self::assertArrayNotHasKey('Article[password]', $scope['fields']);
        self::assertSame('/admin/collaborate/__action__', $configuration['url']);
        self::assertSame('collaborate-draft-token', $configuration['csrf']);
        self::assertTrue($configuration['isNew']);
        self::assertSame('/admin/article/__record__/edit', $configuration['editUrl']);
        self::assertStringContainsString('draft=', (string) $view->vars['action']);
        self::assertStringContainsString('draft=', $configuration['invitation']);
        self::assertSame(
            [
                'replayConnected' => 20_000,
                'replayDisconnected' => 4000,
                'joinRetry' => 10_000,
                'nextEditorGrace' => 7000,
                'labelLength' => 120,
            ],
            $configuration['config'],
        );
        $messages = $configuration['messages'];
        // The bar's states, its dialogs and the notices name who did what with a %name% placeholder.
        self::assertSame(array_keys(CollaborateFormExtension::MESSAGES), array_keys($messages));
        // Each in the page's language, from the collaborate domain.
        self::assertSame('[All changes saved by %name%.]', $messages['savedBy']);
        self::assertSame('[Discard unsaved changes?]', $messages['confirmDiscardTitle']);
        self::assertSame('[Use the saved record?]', $messages['confirmSavedTitle']);
        self::assertSame('[Copy invitation link]', $messages['copyInvitation']);
        self::assertArrayNotHasKey('confirmDiscard', $messages);
    }

    public function testTheSchemaOptionSelectsTheReducedEditor(): void
    {
        $fields = $this->scope($this->form(['compact' => true])->createView())['fields'];

        self::assertSame('ckeditor5-49.1.0:collaborate-2:rich:basic', $fields['en:Article[body]']['schema'] ?? null);
        // A plain text control has no such option.
        self::assertSame('ckeditor5-49.1.0:collaborate-2:text:full', $fields['en:Article[title]']['schema'] ?? null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedDraftKeys(): iterable
    {
        yield 'not hex' => ['manualcheck', '&page=2'];
        yield 'too short' => ['abc123', ''];
        yield 'prefixed' => ['x' . str_repeat('ab', 16), ''];
        yield 'suffixed' => [str_repeat('ab', 16) . 'x', ''];
        yield 'with a trailing line feed' => [str_repeat('ab', 16) . "\n", ''];
    }

    #[DataProvider('malformedDraftKeys')]
    public function testANewFormPostsTheDraftItsGrantWasIssuedFor(string $key, string $rest): void
    {
        // The page's own key is drawn again on every request: the form posts the one it was shown with.
        $this->request->server->set('REQUEST_URI', '/admin/article/new?draft=' . rawurlencode($key) . $rest);
        $this->request->query->set('draft', $key);
        if ('' !== $rest) {
            $this->request->query->set('page', '2');
        }

        $view = $this->form()->createView();

        $configuration = $this->configuration($view);
        $scope = $this->scope($view);
        $action = [];
        $invitation = [];
        parse_str((string) parse_url((string) $view->vars['action'], \PHP_URL_QUERY), $action);
        parse_str((string) parse_url($configuration['invitation'], \PHP_URL_QUERY), $invitation);
        self::assertIsString($action['draft'] ?? null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $action['draft']);
        self::assertSame($action['draft'], $invitation['draft'] ?? null);
        self::assertNotSame($key, $action['draft']);
        self::assertSame('/admin/article/new', parse_url((string) $view->vars['action'], \PHP_URL_PATH));
        self::assertSame($this->access()->draftId(Article::class, 'new:' . $action['draft']), $scope['id']);
        if ('' !== $rest) {
            self::assertSame('2', $action['page'] ?? null);
            // The invitation opens the same page, with the draft's key.
            self::assertSame('2', $invitation['page'] ?? null);
        }
        // The same request renders the same key again.
        self::assertSame($scope['id'], $this->scope($this->form()->createView())['id']);
    }

    public function testANewFormKeepsAWellFormedDraftKeyInItsAction(): void
    {
        $key = str_repeat('ab', 16);
        $this->request->server->set('REQUEST_URI', '/admin/article/new?draft=' . $key);
        $this->request->query->set('draft', $key);

        $view = $this->form()->createView();

        // An empty action posts to the page's own URL, which carries the key.
        self::assertSame('', $view->vars['action']);
        self::assertSame($this->access()->draftId(Article::class, 'new:' . $key), $this->scope($view)['id']);
    }

    public function testAFormTooLargeToShareIsEditedWithoutADraftAndLogged(): void
    {
        // Its grant, sent with one update, would exceed the collaboration request limit.
        $this->article->body = str_repeat('x', 1_600_000);
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                'The {entity} form is too large to share as a draft; it is edited without one.',
                self::callback(
                    static fn(array $context): bool => (
                        Article::class === $context['entity']
                        && \is_int($context['grant_bytes'] ?? null)
                        && $context['grant_bytes'] > (2_097_152 - 262_144)
                    ),
                ),
            );
        $this->extension = ($this->extensionFactory)(true, null, $logger);
        $this->rebuild();

        $view = $this->form()->createView();

        self::assertArrayNotHasKey('data-collaborate', self::vars($view, 'attr'));
        self::assertStringNotContainsString('draft=', (string) $view->vars['action']);
    }

    public function testTextValuesUseTheLineBreaksOfTheBrowserControl(): void
    {
        // A textarea's value reads LF; a CRLF baseline would make the first keystroke rewrite every line.
        $this->article->title = "a\r\nb\rc";
        $this->article->body = "<p>a</p>\r\n<p>b</p>";
        $scope = $this->scope($this->form()->createView());
        self::assertSame("a\nb\nc", $scope['fields']['en:Article[title]']['initial']);
        self::assertSame("<p>a</p>\n<p>b</p>", $scope['fields']['en:Article[body]']['initial']);
    }

    public function testSameRecordUsesOneRoomButSeparatesTranslatedValuesByLocale(): void
    {
        $this->page->page = PageContext::EDIT;
        $english = $this->scope($this->form()->createView());
        $this->request->setLocale('fr');
        $translated = $this->scope($this->form()->createView());
        self::assertSame($this->access()->draftId(Article::class, '7'), $english['id']);
        self::assertSame(DraftAccessCheckerInterface::UPDATE, $english['permission']);
        self::assertSame($english['id'], $translated['id']);
        self::assertArrayHasKey('fr:Article[title]', $translated['fields']);
        self::assertArrayNotHasKey('en:Article[title]', $translated['fields']);
        self::assertNull($this->configuration($this->form()->createView())['invitation']);
    }

    public function testCollectionsUseStableEntityKeysAndExposeAuthorizedMembershipPrototypes(): void
    {
        $child = new Article();
        $child->id = 42;
        $child->title = 'Child';
        $this->article->children->add($child);
        $form = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('children', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => ['data_class' => Article::class],
                'allow_add' => true,
                'allow_delete' => true,
            ])
            ->getForm();
        self::assertTrue($form->get('children')->has('i42'));
        $view = $form->createView();
        self::assertSame(
            'Article[children]',
            self::vars($view->children['children'], 'row_attr')['data-collaborate-collection'],
        );
        $scope = $this->scope($view);
        self::assertSame(
            [
                'type' => 'member',
                'initial' => ['alive' => true, 'order' => 1, 'recordId' => '42'],
                'unordered' => true,
            ],
            $scope['fields']['Article[children][@i42]'],
        );
        // An entry the page adds is not alive until it is.
        self::assertSame(
            [
                'type' => 'member',
                'initial' => ['alive' => false, 'order' => 0, 'recordId' => null],
                'unordered' => true,
            ],
            $scope['fields']['Article[children][__member__]'],
        );
        self::assertSame(
            ['type' => 'collection', 'initial' => ['i42'], 'unordered' => true],
            $scope['fields']['Article[children][__collection__]'],
        );
        // Without a `position` child the submitted order is not stored.
        foreach (['[@i42]', '[__member__]', '[__collection__]'] as $suffix) {
            self::assertTrue($scope['fields']['Article[children]' . $suffix]['unordered'] ?? false);
        }
    }

    public function testCollectionsWhoseEntriesStoreAPositionKeepTheirOrder(): void
    {
        $child = new Article();
        $child->id = 42;
        $this->article->children->add($child);
        foreach ([true, false] as $prototype) {
            $form = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
                'data_class' => Article::class,
            ])->add('children', CollectionType::class, [
                'entry_type' => PositionedEntryType::class,
                'allow_add' => $prototype,
            ])->getForm();
            $scope = $this->scope($form->createView());
            self::assertArrayNotHasKey('unordered', $scope['fields']['Article[children][@i42]']);
            self::assertArrayNotHasKey('unordered', $scope['fields']['Article[children][__collection__]']);
        }
        $this->article->children->clear();
        $form = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ])->add('children', CollectionType::class, [
            'entry_type' => PositionedEntryType::class,
            'allow_add' => true,
        ])->getForm();
        $scope = $this->scope($form->createView());
        self::assertArrayNotHasKey('unordered', $scope['fields']['Article[children][__member__]']);
    }

    public function testACollectionRowIsMarkedOnlyOnAPageThatSharesItsForm(): void
    {
        $build = fn(): FormView => $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ])->add('children', CollectionType::class, ['entry_type' => FormType::class])->getForm()->createView();
        self::assertSame(
            'Article[children]',
            self::vars($build()->children['children'], 'row_attr')['data-collaborate-collection'] ?? null,
        );
        // No draft, no collection controller: its rows stay as rendered.
        $this->page->page = null;
        self::assertArrayNotHasKey('data-collaborate-collection', self::vars(
            $build()->children['children'],
            'row_attr',
        ));
        $this->page->page = PageContext::NEW;
        $this->granted = false;
        self::assertArrayNotHasKey('data-collaborate-collection', self::vars(
            $build()->children['children'],
            'row_attr',
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function formThemes(): iterable
    {
        foreach ([
            'form_div_layout',
            'form_table_layout',
            'bootstrap_3_layout',
            'bootstrap_3_horizontal_layout',
            'bootstrap_4_layout',
            'bootstrap_4_horizontal_layout',
            'bootstrap_5_layout',
            'bootstrap_5_horizontal_layout',
            'foundation_5_layout',
            'foundation_6_layout',
            'tailwind_2_layout',
            'daisyui_5_layout',
        ] as $theme) {
            // A theme the installed Symfony does not ship yet (daisyUI's came with 7.4) is left out.
            if (!is_file(self::formThemeDirectory() . '/' . $theme . '.html.twig')) {
                continue;
            }
            yield $theme => [$theme . '.html.twig'];
        }
    }

    private static function formThemeDirectory(): string
    {
        $file = new \ReflectionClass(FormExtension::class)->getFileName();
        self::assertIsString($file);

        return \dirname($file, 2) . '/Resources/views/Form';
    }

    /**
     * Every stock theme renders the rows, the collection widget and the entries the extension marks, so the
     * scripts find a field's row and a collection's entries whatever the theme.
     */
    #[DataProvider('formThemes')]
    public function testEveryStockFormThemeRendersTheMarkedRowsAndEntries(string $theme): void
    {
        $child = new Article();
        $child->id = 42;
        $child->title = 'Child';
        $this->article->children->add($child);
        $form = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('title', TextType::class, ['label' => 'Title label'])
            ->add('body', RichTextType::class, ['label' => 'Body label'])
            ->add('status', ChoiceType::class, [
                'label' => 'Status label',
                'mapped' => false,
                'expanded' => true,
                'choices' => ['Draft' => 'draft', 'Published' => 'published'],
            ])
            ->add('featured', CheckboxType::class, [
                'label' => 'Featured label',
                'mapped' => false,
                'required' => false,
            ])
            ->add('children', CollectionType::class, [
                'label' => 'Children label',
                'entry_type' => PositionedEntryType::class,
                'entry_options' => ['label' => 'Entry label'],
                'allow_add' => true,
                'prototype_name' => '__child__',
            ])
            ->getForm();
        $twig = new Environment(new FilesystemLoader([self::formThemeDirectory()]), ['strict_variables' => true]);
        $engine = new TwigRendererEngine([$theme], $twig);
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            FormRenderer::class => static fn(): FormRenderer => new FormRenderer($engine),
        ]));
        $twig->addExtension(new FormExtension());
        $twig->addExtension(new TranslationExtension());
        $html = $twig->createTemplate('{{ form(form) }}')->render(['form' => $form->createView()]);
        $page = new Crawler('<!DOCTYPE html><html><body>' . $html . '</body></html>');

        $rowOf = static function (string $control) use ($page, $theme): Crawler {
            $row = $page->filter($control)->first()->closest('[data-collaborate-row]');
            self::assertNotNull($row, $control . ' has a row in ' . $theme);

            return $row;
        };
        foreach ([
            'input[name="Article[title]"]' => 'Title label',
            'textarea[name="Article[body]"]' => 'Body label',
            'input[name="Article[status]"]' => 'Status label',
            'input[name="Article[featured]"]' => 'Featured label',
            'input[name="Article[children][i42][title]"]' => 'Title',
        ] as $control => $label) {
            self::assertStringContainsString($label, $rowOf($control)->text(), $control . ' in ' . $theme);
        }

        $collection = $page->filter('[data-collaborate-collection="Article[children]"]');
        self::assertCount(1, $collection, $theme);
        self::assertStringContainsString('Children label', $collection->text(), $theme);
        $widget = $collection->filter('[data-collaborate-entries="Article[children]"]');
        self::assertCount(1, $widget, $theme);
        self::assertSame('__child__', $widget->attr('data-collaborate-placeholder'));
        $entry = $page->filter('input[name="Article[children][i42][title]"]')->closest('[data-collaborate-entry]');
        self::assertNotNull($entry, $theme);
        self::assertCount(1, $widget->filter('[data-collaborate-entry]'), $theme);
        self::assertStringContainsString('Entry label', $entry->text(), $theme);
        $prototype = (string) $widget->attr('data-prototype');
        self::assertMatchesRegularExpression('/^\s*<\w+[^>]*\sdata-collaborate-entry[\s=>]/', $prototype, $theme);
        self::assertStringContainsString('Article[children][__child__][title]', $prototype, $theme);
        self::assertStringContainsString('data-collaborate-row', $prototype, $theme);
    }

    public function testMarkingRowsKeepsTheirOwnAttributes(): void
    {
        $view = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('title', TextType::class, ['row_attr' => ['class' => 'mb-3', 'data-collaborate-row' => 'kept']])
            ->getForm()
            ->createView();
        self::assertSame(
            ['class' => 'mb-3', 'data-collaborate-row' => 'kept'],
            $view->children['title']->vars['row_attr'],
        );
        // The root form has no row of its own to mark.
        self::assertArrayNotHasKey('data-collaborate-row', self::rowAttributes($view));
    }

    /** @return array<array-key, mixed> */
    private static function rowAttributes(FormView $view): array
    {
        self::assertIsArray($view->vars['row_attr']);

        return $view->vars['row_attr'];
    }

    public function testRowsAreMarkedOnlyOnAPageThatSharesItsForm(): void
    {
        $this->page->page = null;
        self::assertArrayNotHasKey(
            'data-collaborate-row',
            self::rowAttributes($this->form()->createView()->children['title']),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function collectionsOutsideTheSchema(): iterable
    {
        yield 'disabled' => [['disabled' => true], []];
        yield 'unmapped' => [['mapped' => false], []];
        yield 'under a disabled form' => [[], ['disabled' => true]];
        yield 'under an unmapped form' => [[], ['mapped' => false]];
    }

    /**
     * @param array<string, mixed> $options      the collection's
     * @param array<string, mixed> $groupOptions its parent's, a form between it and the root form
     */
    #[DataProvider('collectionsOutsideTheSchema')]
    public function testACollectionLeftOutOfTheSchemaIsNotMarked(array $options, array $groupOptions): void
    {
        $child = new Article();
        $child->id = 42;
        $this->article->children->add($child);
        if (false === ($options['mapped'] ?? true)) {
            // An unmapped collection shows the entries it is given.
            $options['data'] = [$child];
        }
        $builder = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ]);
        $builder->add($builder->create('group', FormType::class, ['inherit_data' => true]
        + $groupOptions)->add('children', CollectionType::class, [
            'entry_type' => PositionedEntryType::class,
            'allow_add' => true,
        ] + $options));
        $builder->add('categories', CollectionType::class, ['entry_type' => FormType::class]);
        $view = $builder->getForm()->createView();

        $collection = $view->children['group']->children['children'];
        self::assertArrayNotHasKey('data-collaborate-collection', self::vars($collection, 'row_attr'));
        // Nor is a collection inside its entries or its prototype.
        $fields = $this->scope($view)['fields'];
        self::assertSame([], array_filter(array_keys($fields), static fn(string $key): bool => str_contains(
            $key,
            '[children]',
        )));
        // Its rows render, and the collections of the schema are still marked.
        self::assertCount(1, $collection->children);
        self::assertSame(
            'Article[categories]',
            self::vars($view->children['categories'], 'row_attr')['data-collaborate-collection'] ?? null,
        );
    }

    public function testACollectionWithASensitiveNameIsNotMarked(): void
    {
        $account = new Account(['ROLE_USER']);
        $this->page->entity = $account;
        $view = $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('api_key', CollectionType::class, [
            'entry_type' => TextType::class,
            'property_path' => 'roles',
        ])->getForm()->createView();

        self::assertArrayNotHasKey('data-collaborate-collection', self::vars($view->children['api_key'], 'row_attr'));
        self::assertSame([], $this->scope($view)['fields']);
    }

    public function testANestedCollectionIsMarkedWithItsPath(): void
    {
        $child = new Article();
        $child->id = 42;
        $this->article->children->add($child);
        $view = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, [
                'data_class' => Article::class,
            ])
            ->add('children', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => ['data_class' => Article::class],
            ])
            ->getForm();
        $view->get('children')->get('i42')->add('children', CollectionType::class, ['entry_type' => FormType::class]);

        self::assertSame(
            'Article[children][i42][children]',
            self::vars(
                $view->createView()->children['children']->children['i42']->children['children'],
                'row_attr',
            )['data-collaborate-collection'] ?? null,
        );
    }

    public function testOrdinarySubmissionsAndNonEditPagesRemainUsable(): void
    {
        $form = $this->form();
        $form->submit(['title' => 'Submitted', 'body' => 'Body']);
        self::assertSame('Submitted', $this->article->title);
        $this->page->page = null;
        $view = $this->form()->createView();
        self::assertArrayNotHasKey('data-collaborate', self::vars($view, 'attr'));
        $this->page->page = PageContext::EDIT;
        $this->canEdit = false;
        self::assertArrayNotHasKey('data-collaborate', self::vars($this->form()->createView(), 'attr'));
        $this->canEdit = true;
        $this->granted = false;
        self::assertArrayNotHasKey('data-collaborate', self::vars($this->form()->createView(), 'attr'));
        $this->granted = true;
        // A user the collaborator provider cannot name shares no draft either.
        $this->user = new TestUser();
        self::assertArrayNotHasKey('data-collaborate', self::vars($this->form()->createView(), 'attr'));
        self::assertContains(FormType::class, iterator_to_array(CollaborateFormExtension::getExtendedTypes()));
    }

    public function testWithoutAFormContextTheExtensionIsInert(): void
    {
        $this->extension = ($this->extensionFactory)(true, null, null, [], false);
        $this->rebuild();
        $child = new Article();
        $child->id = 42;
        $this->article->children->add($child);

        $form = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('title', TextType::class)
            ->add('children', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => [
                    'data_class' => Article::class,
                ],
            ])
            ->getForm();
        $view = $form->createView();

        self::assertTrue($form->get('children')->has('0'));
        self::assertArrayNotHasKey('data-collaborate', self::vars($view, 'attr'));
        self::assertArrayNotHasKey('data-collaborate-collection', self::vars($view->children['children'], 'row_attr'));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function submittedPages(): iterable
    {
        foreach ([PageContext::NEW, PageContext::EDIT] as $page) {
            foreach (['en', 'fr'] as $locale) {
                yield $page . ' ' . $locale => [$page, $locale, true];
                yield $page . ' ' . $locale . ' without JavaScript' => [$page, $locale, false];
            }
        }
    }

    #[DataProvider('submittedPages')]
    public function testInvalidSubmissionKeepsTheSavedBaselineInTheRenderedGrant(
        string $page,
        string $locale,
        bool $collaborating,
    ): void {
        $this->page->page = $page;
        $this->request->setLocale($locale);
        $form = $this->form();
        $configuration = $this->configuration($form->createView());
        $before = $this->scope($form->createView());
        if ($collaborating) {
            $this->request->request->set('_collaborate_grant', $configuration['grant']);
            // The saving editor is named to the others.
            $this->save
                ->expects($this->once())
                ->method('begin')
                ->with(self::anything(), self::anything(), self::anything(), 'Alice');
        } else {
            $this->save->expects($this->never())->method('begin');
        }
        $form->submit(['title' => 'Unsaved title', 'body' => 'Unsaved body']);
        $form->addError(new FormError('Another field is invalid.'));
        self::assertFalse($form->isValid());
        $after = $this->scope($form->createView());
        self::assertSame($before['id'], $after['id']);
        self::assertSame($before['fields'], $after['fields']);
        self::assertSame('Unsaved title', $form->get('title')->getViewData());
        self::assertSame('Unsaved body', $form->get('body')->getViewData());
    }

    public function testCompositeCollectionIdentifiersHaveStableLegalKeysAndKeepTheirRecordIdentity(): void
    {
        $first = new Membership(2, 1180, 'editor');
        $second = new Membership(2, 1180, 'reviewer');
        $record = (object) ['items' => [$first, $second]];
        $this->page->entity = $record;
        $build = fn(): FormInterface => $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('items', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => ['data_class' => Membership::class],
                'allow_add' => true,
                'allow_delete' => true,
            ])
            ->getForm();
        $form = $build();
        $keys = array_keys($form->get('items')->all());
        self::assertCount(2, array_unique($keys));
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,80}$/D', (string) $key);
        }
        $scope = $this->scope($form->createView());
        $membership = $scope['fields']['Record[items][@' . $keys[0] . ']'];
        self::assertIsArray($membership['initial']);
        self::assertSame($first->id, $membership['initial']['recordId']);
        $record->items = [$second, $first];
        self::assertSame(array_reverse($keys), array_keys($build()->get('items')->all()));
        $form->submit(['items' => [$keys[0] => [], $keys[1] => []]]);
        self::assertSame($first, $form->get('items')->get((string) $keys[0])->getData());
    }

    public function testAnEntryOfAMappedEntityIsKeyedByItsDoctrineIdentifier(): void
    {
        $tag = new Tag();
        $tag->id = 5;
        $record = (object) ['tags' => [
            $tag,
            'plain',
            new class implements \Stringable {
                public \Stringable $id;

                public function __construct()
                {
                    $this->id = new class implements \Stringable {
                        public function __toString(): string
                        {
                            return 'uuid-1';
                        }
                    };
                }

                public function __toString(): string
                {
                    return 'entry';
                }
            },
        ]];
        $this->page->entity = $record;
        $metadata = $this->createStub(PersistenceClassMetadata::class);
        $metadata->method('getIdentifierValues')->willReturn(['id' => 'mapped-5']);
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getClassMetadata')->willReturn($metadata);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry
            ->method('getManagerForClass')
            ->willReturnCallback(static fn(string $class): ?ObjectManager => Tag::class === $class ? $manager : null);
        $this->extension = ($this->extensionFactory)(true, null, null, [], true, new RecordIdentifier($registry));
        $this->rebuild();

        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('tags', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => [
                    'compound' => false,
                ],
            ])
            ->getForm();

        self::assertSame(['imapped-5', 'p1', 'iuuid-1'], array_keys($form->get('tags')->all()));
    }

    public function testSavedAutocompleteSnapshotUsesItsIdentityMapperAndCurrentEntityIdentifier(): void
    {
        $tag = new Tag();
        $tag->id = 42;
        $record = (object) ['tag' => $tag];
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder->add('tag', FormType::class, ['data_class' => Tag::class]);
        $association = $builder->get('tag');
        $association->setDataMapper(new CrudAutocompleteType($this->createStub(Environment::class)));
        $association->add('autocomplete', TextType::class, ['property_path' => '[autocomplete]']);
        $association->get('autocomplete')->addModelTransformer(
            new CallbackTransformer(
                static fn(Tag $value): string => (string) $value->id,
                static fn(string $value): Tag => $tag,
            ),
        );
        $form = $builder->getForm();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->expects($this->once())
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit(['tag' => ['autocomplete' => '42']]);
        $tag->id = 84;
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        self::assertSame('84', $snapshot()['Record[tag][autocomplete]']);
    }

    public function testSavedCompoundDateSnapshotReadsTransformedChildren(): void
    {
        $record = (object) ['when' => new \DateTime('2026-10-16 12:30:00')];
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder->add('when', DateTimeType::class, ['widget' => 'choice']);
        $form = $builder->getForm();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit([
            'when' => [
                'date' => ['year' => '2026', 'month' => '10', 'day' => '16'],
                'time' => ['hour' => '12', 'minute' => '30'],
            ],
        ]);
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        self::assertSame('2026', $snapshot()['Record[when][date][year]']);
        self::assertSame('30', $snapshot()['Record[when][time][minute]']);
    }

    public function testSignedSubmissionsAcquireTheGuardAndCaptureValidatedValues(): void
    {
        $form = $this->form();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->expects($this->once())
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit(['title' => 'Changed', 'body' => 'Body']);
        // The values are read once the record is persisted, never at submission.
        self::assertFalse($this->request->attributes->has('_collaborate_values'));
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        self::assertSame('Changed', $snapshot()['en:Article[title]']);
        self::assertSame('Body', $snapshot()['en:Article[body]']);
    }

    public function testRejectsCapabilitiesIssuedForAnotherRecord(): void
    {
        $grant = $this->access()->issue(
            [
                'id' => 'other',
                'entity' => Article::class,
                'permission' => 'create',
                'new' => true,
                'draft' => 'draft',
                'fields' => [],
            ],
            7,
            time(),
            $this->user->getRoles(),
        );
        $this->request->request->set('_collaborate_grant', $grant);
        $this->expectException(AccessDeniedHttpException::class);
        $this->form()->submit(['title' => 'Changed']);
    }

    public function testScalarCollectionsUseStableKeysAndKeepSubmittedOrder(): void
    {
        $account = new Account(['ROLE_USER', 'ROLE_ADMIN']);
        $this->page->entity = $account;
        $this->page->page = PageContext::EDIT;
        $build = /** @param array<string, mixed> $options */ fn(array $options = [
            'allow_add' => true,
            'allow_delete' => true,
        ]): FormInterface => $this->factory
            ->createNamedBuilder('Account', FormType::class, $account, ['data_class' => Account::class])
            ->add('roles', CollectionType::class, ['entry_type' => TextType::class] + $options)
            ->getForm();
        $form = $build();
        self::assertTrue($form->get('roles')->has('p0'));
        $scope = $this->scope($form->createView());
        self::assertArrayHasKey('Account[roles][__name__]', $scope['fields']);
        $form->submit(['roles' => ['p1' => 'ROLE_ADMIN', 'p0' => 'ROLE_USER']]);
        self::assertSame(['p1', 'p0'], array_keys($form->get('roles')->all()));
        self::assertSame('ROLE_USER', $form->get('roles')->get('p0')->getData());
        // The stable keys stay in the form: the record stores a list, in the submitted order.
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $account->roles);
        $build()->submit(['roles' => ['p1' => 'ROLE_USER', 'new' => 'ROLE_EDITOR']]);
        self::assertSame(['ROLE_USER', 'ROLE_EDITOR'], $account->roles);
        // A keyed array keeps its own keys.
        $account->roles = ['main' => 'ROLE_USER'];
        $build([])->submit(['roles' => ['main' => 'ROLE_ADMIN']]);
        self::assertSame(['main' => 'ROLE_ADMIN'], $account->roles);
    }

    public function testSavedScalarCollectionSnapshotReadsTheStoredListByStableKey(): void
    {
        $account = new Account(['ROLE_USER', 'ROLE_ADMIN']);
        $this->page->entity = $account;
        $this->page->page = PageContext::EDIT;
        $form = $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('roles', CollectionType::class, [
            'entry_type' => TextType::class,
            'allow_add' => true,
            'allow_delete' => true,
        ])->getForm();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit(['roles' => ['p1' => 'ROLE_ADMIN', 'p0' => 'ROLE_EDITOR']]);
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        $values = $snapshot();
        self::assertSame(['ROLE_ADMIN', 'ROLE_EDITOR'], $account->roles);
        self::assertSame('ROLE_EDITOR', $values['Account[roles][p0]']);
        self::assertSame('ROLE_ADMIN', $values['Account[roles][p1]']);
    }

    public function testSavedSnapshotReadsANumericPropertyAsTheStringItsTextControlShows(): void
    {
        $record = new class {
            public int $year = 0 {
                set(int|string $value) => (int) $value;
            }
            public float $ratio = 0.0 {
                set(float|string $value) => is_numeric($value) ? (float) $value : 0.0;
            }
        };
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $form = $this->factory->createNamedBuilder('Record', FormType::class, $record, [
            'data_class' => $record::class,
        ])->add('year', TextType::class)->add('ratio', TextType::class)->getForm();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit(['year' => '2026', 'ratio' => '1.5']);
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        $values = $snapshot();
        self::assertSame('2026', $values['Record[year]']);
        self::assertSame('1.5', $values['Record[ratio]']);
    }

    /** @param array<string, mixed> $options */
    private function tracks(object $record, array $options = []): FormInterface
    {
        $this->page->entity = $record;

        return $this->factory
            ->createNamedBuilder('Album', FormType::class, $record, ['data_class' => $record::class])
            ->add(
                'tracks',
                CollectionType::class,
                $options
                + [
                    'entry_type' => TrackType::class,
                    'allow_add' => true,
                    'allow_delete' => true,
                ],
            )
            ->getForm();
    }

    private function track(int $id, string $title): Track
    {
        $track = new Track(title: $title);
        $track->id = $id;

        return $track;
    }

    public function testACollectionEditedByReferenceStaysTheRecordsOwn(): void
    {
        $album = new Album();
        $collection = $album->tracks;
        $first = $this->track(1, 'First');
        $second = $this->track(2, 'Second');
        // Not a list: an earlier removal left a gap.
        $collection->set(3, $first);
        $collection->set(5, $second);

        $form = $this->tracks($album);
        self::assertSame(['i1', 'i2'], array_keys($form->get('tracks')->all()));
        $form->submit(['tracks' => ['i1' => ['title' => 'First'], 'i2' => ['title' => 'Edited']]]);
        self::assertSame($collection, $album->tracks);
        self::assertSame([3 => $first, 5 => $second], $collection->toArray());
        self::assertSame('Edited', $second->title);

        // Reordered: the record's collection stores no order.
        $this->tracks($album)->submit([
            'tracks' => ['i2' => ['title' => 'Edited'], 'i1' => ['title' => 'First']],
        ]);
        self::assertSame([3 => $first, 5 => $second], $collection->toArray());

        $this->tracks($album)->submit([
            'tracks' => ['n1' => ['title' => 'Added'], 'i2' => ['title' => 'Edited']],
        ]);
        self::assertSame($collection, $album->tracks);
        self::assertSame([5, 6], $collection->getKeys());
        self::assertSame($second, $collection->get(5));
        self::assertSame('Added', $collection->get(6)?->title);

        $this->tracks($album)->submit(['tracks' => []]);
        self::assertSame($collection, $album->tracks);
        self::assertSame([], $collection->toArray());
    }

    public function testACollectionEditedByValueIsLeftToTheRecordsSetter(): void
    {
        $track = $this->track(1, 'First');
        $former = new ArrayCollection([$track]);
        $record = (object) ['tracks' => $former];

        $this->tracks($record, ['by_reference' => false])->submit(['tracks' => ['n1' => ['title' => 'Added']]]);

        // The setter takes the submitted entries; the form changed nothing of what the record held.
        self::assertSame([$track], $former->toArray());
        self::assertNotSame($former, $record->tracks);
        // By the keys of the page's entries.
        self::assertSame(
            ['n1' => 'Added'],
            $record->tracks->map(static fn(Track $track): string => $track->title)->toArray(),
        );
    }

    public function testACollectionGivenOtherDataForgetsTheFormer(): void
    {
        $former = new ArrayCollection([$this->track(1, 'Former')]);
        $record = (object) ['tracks' => $former];
        $empty = ['empty_data' => static fn(): Collection => new ArrayCollection()];
        $form = $this->tracks($record, $empty);
        $form->get('tracks')->setData(null);
        $form->submit(['tracks' => ['n1' => ['title' => 'Added']]]);
        self::assertSame(['Former'], $former->map(static fn(Track $track): string => $track->title)->toArray());
        self::assertNotSame($former, $record->tracks);

        // A list, then an array whose keys say something.
        $record = (object) ['tracks' => [$this->track(1, 'Former')]];
        $form = $this->tracks($record);
        $form->get('tracks')->setData(['en' => new Track(title: 'Hello')]);
        $form->submit(['tracks' => ['en' => ['title' => 'Hello']]]);
        self::assertSame(['en'], array_keys($record->tracks));
    }

    public function testAnEntryAddedToAKeyedCollectionKeepsItsKey(): void
    {
        $collection = new ArrayCollection(['en' => $this->track(1, 'Hello'), 'n1' => $this->track(2, 'Other')]);
        $record = (object) ['tracks' => $collection];

        $this->tracks($record)->submit([
            'tracks' => [
                'i1' => ['title' => 'Hello'],
                'i2' => ['title' => 'Other'],
                'fr' => ['title' => 'Bonjour'],
                // The record holds another entry under that key, which the page names by its record.
                'n1' => ['title' => 'Added'],
            ],
        ]);

        self::assertSame($collection, $record->tracks);
        self::assertSame(
            ['en' => 'Hello', 'n1' => 'Other', 'fr' => 'Bonjour', 0 => 'Added'],
            $collection->map(static fn(Track $track): string => $track->title)->toArray(),
        );
    }

    public function testAnEntryACollectionHoldsTwiceIsRemovedWhole(): void
    {
        $twice = $this->track(1, 'Twice');
        $other = $this->track(2, 'Other');
        $collection = new ArrayCollection([$twice, $other, $twice]);
        $record = (object) ['tracks' => $collection];
        $rows = ['i1' => ['title' => 'Twice'], 'i2' => ['title' => 'Other']];

        $this->tracks($record)->submit(['tracks' => $rows]);
        self::assertSame([$twice, $other, $twice], $collection->toArray());

        // The entry before the removed one is unchanged.
        $kept = new ArrayCollection([$other, $twice, $twice]);
        $this->tracks((object) ['tracks' => $kept])->submit(['tracks' => ['i2' => $rows['i2']]]);
        self::assertSame([$other], $kept->toArray());

        $this->tracks($record)->submit(['tracks' => ['i2' => $rows['i2']]]);
        self::assertSame([1 => $other], $collection->toArray());

        // Two entries of one identifier stay two: the form shows the last.
        $first = $this->track(1, 'First');
        $last = $this->track(1, 'Last');
        $record->tracks = new ArrayCollection([$first, $last]);
        $this->tracks($record)->submit(['tracks' => ['i1' => ['title' => 'Edited']]]);
        self::assertSame([$first, $last], $record->tracks->toArray());
        self::assertSame(['First', 'Edited'], [$first->title, $last->title]);

        // An entry its form replaces is replaced wherever it is.
        $replaced = new ArrayCollection([$last, $last]);
        $record->tracks = $replaced;
        $this->tracks($record, ['entry_options' => ['by_reference' => false]])->submit([
            'tracks' => ['i1' => ['title' => 'Replaced']],
        ]);
        self::assertNotSame($last, $replaced->get(0));
        self::assertSame($replaced->get(0), $replaced->get(1));
        self::assertSame([0, 1], $replaced->getKeys());
    }

    public function testACollectionEditedByReferenceNeedsNoSetter(): void
    {
        $record = new class(new ArrayCollection([$this->track(1, 'First')])) {
            /** @param Collection<int, Track> $tracks */
            public function __construct(
                private readonly Collection $tracks,
            ) {}

            /** @return Collection<int, Track> */
            public function getTracks(): Collection
            {
                return $this->tracks;
            }
        };
        $collection = $record->getTracks();

        $this->tracks($record)->submit([
            'tracks' => ['i1' => ['title' => 'Edited'], 'n1' => ['title' => 'Added']],
        ]);

        self::assertSame($collection, $record->getTracks());
        self::assertSame(
            ['Edited', 'Added'],
            $collection->map(static fn(Track $track): string => $track->title)->toArray(),
        );
    }

    public function testACollectionEditedByValueGoesThroughTheAdderAndRemover(): void
    {
        $record = new class(new ArrayCollection([$this->track(1, 'First'), $this->track(2, 'Second')])) {
            /** @var list<string> */
            public array $calls = [];

            /** @param Collection<int, Track> $tracks */
            public function __construct(
                private readonly Collection $tracks,
            ) {}

            /** @return Collection<int, Track> */
            public function getTracks(): Collection
            {
                return $this->tracks;
            }

            public function addTrack(Track $track): void
            {
                $this->calls[] = 'add ' . $track->title;
                $this->tracks->add($track);
            }

            public function removeTrack(Track $track): void
            {
                $this->calls[] = 'remove ' . $track->title;
                $this->tracks->removeElement($track);
            }
        };

        $this->tracks($record, ['by_reference' => false])->submit([
            'tracks' => ['i2' => ['title' => 'Second'], 'n1' => ['title' => 'Added']],
        ]);

        self::assertSame(['remove First', 'add Added'], $record->calls);
    }

    /** Rebuilds the form factory with Symfony's validation, whose extension comes after this one or before. */
    private function validated(bool $last = true): void
    {
        $validation = new ValidatorExtension(
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            false,
        );
        $builder = Forms::createFormFactoryBuilder()->addTypes($this->getTypes());
        if ($last) {
            // The factory asks the extensions of its own types and type extensions last.
            $this->factory = $builder->addExtensions([
                new PreloadedExtension([], [FormType::class => [$this->extension]]),
                $validation,
            ])->getFormFactory();

            return;
        }
        $this->factory = $builder->addExtension($validation)->addTypeExtension($this->extension)->getFormFactory();
    }

    /** @return list<string> the fields of a submitted form that show an error, each as its path */
    private static function refused(FormInterface $form, string $path = ''): array
    {
        $fields = array_map(static fn(): string => $path, iterator_to_array($form->getErrors(), false));
        foreach ($form as $name => $child) {
            $fields = [...$fields, ...self::refused($child, $path . '[' . $name . ']')];
        }

        return $fields;
    }

    /** @param list<Track> $tracks */
    private static function album(array $tracks): Album
    {
        $album = new Album();
        foreach ($tracks as $track) {
            $album->tracks->add($track);
        }

        return $album;
    }

    /** @param list<Track> $tracks */
    private static function listOfTracks(array $tracks): object
    {
        return new class($tracks) {
            /** @param list<Track> $tracks */
            public function __construct(
                #[Assert\Valid]
                public array $tracks,
            ) {}
        };
    }

    /** @param list<Track> $tracks */
    private static function tracksWithAnAdder(array $tracks): object
    {
        return new class(new ArrayCollection($tracks)) {
            /** @param Collection<int, Track> $tracks */
            public function __construct(
                #[Assert\Valid]
                private readonly Collection $tracks,
            ) {}

            /** @return Collection<int, Track> */
            public function getTracks(): Collection
            {
                return $this->tracks;
            }

            public function addTrack(Track $track): void
            {
                $this->tracks->add($track);
            }

            public function removeTrack(Track $track): void
            {
                $this->tracks->removeElement($track);
            }
        };
    }

    /** @return iterable<string, array{0: \Closure(list<Track>): object, 1?: bool, 2?: bool}> */
    public static function collectionsOfValidatedEntries(): iterable
    {
        yield 'a collection edited by reference' => [self::album(...)];
        yield 'a collection edited by reference, this extension first' => [self::album(...), true, false];
        yield 'a collection its setter replaces' => [self::album(...), false];
        yield 'a plain array' => [self::listOfTracks(...)];
        yield 'a collection its adder and remover change' => [self::tracksWithAnAdder(...), false];
        yield 'a collection with an adder and a remover, edited by reference' => [self::tracksWithAnAdder(...)];
    }

    /** @param \Closure(list<Track>): object $record */
    #[DataProvider('collectionsOfValidatedEntries')]
    public function testAViolationOfAnEntryIsShownByItsField(
        \Closure $record,
        bool $byReference = true,
        bool $validatorLast = true,
    ): void {
        $this->validated($validatorLast);
        $tracks = [$this->track(1, 'One'), $this->track(2, 'Two'), $this->track(3, 'Three')];
        $form = $this->tracks($record($tracks), ['by_reference' => $byReference]);

        // One is removed, Three comes before Two, and two are added.
        $form->submit([
            'tracks' => [
                'i3' => ['title' => Track::REFUSED],
                'i2' => ['title' => 'Two'],
                'n1' => ['title' => 'Added'],
                'n2' => ['title' => Track::REFUSED],
            ],
        ]);

        self::assertSame(['[tracks][i3][title]', '[tracks][n2][title]'], self::refused($form));
    }

    public function testAViolationOfANestedEntryIsShownByItsField(): void
    {
        $this->validated();
        $albums = [];
        foreach ([1, 2] as $id) {
            $album = new Album();
            $album->id = $id;
            $album->tracks->set(4, $this->track(10 * $id, 'Title'));
            $album->tracks->set(7, $this->track((10 * $id) + 1, 'Title'));
            $albums[] = $album;
        }
        $record = new class(new ArrayCollection($albums)) {
            /** @param Collection<int, Album> $albums */
            public function __construct(
                #[Assert\Valid]
                public Collection $albums,
            ) {}
        };
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Shelf', FormType::class, $record, [
            'data_class' => $record::class,
        ]);
        // A group of the page, which has no data of its own.
        $group = $builder->create('group', FormType::class, ['inherit_data' => true]);
        $group->add('albums', CollectionType::class, ['entry_type' => AlbumType::class, 'allow_add' => true]);
        $form = $builder->add($group)->getForm();

        $form->submit([
            'group' => [
                'albums' => [
                    'i1' => ['tracks' => ['i10' => ['title' => 'Title'], 'i11' => ['title' => 'Title']]],
                    'i2' => ['tracks' => ['i21' => ['title' => Track::REFUSED], 'n1' => ['title' => Track::REFUSED]]],
                ],
            ],
        ]);

        self::assertSame(
            [
                '[group][albums][i2][tracks][i21][title]',
                '[group][albums][i2][tracks][n1][title]',
            ],
            self::refused($form),
        );
    }

    public function testAViolationOfAnEntryOfACollectionFormIsShownByItsField(): void
    {
        $this->validated();
        $collection = new ArrayCollection([$this->track(1, 'One'), $this->track(2, 'Two')]);
        $this->page->entity = $collection;
        // The whole form is a collection, which no record holds.
        $form = $this->factory->createNamedBuilder('tracks', CollectionType::class, $collection, [
            'entry_type' => TrackType::class,
            'constraints' => [new Assert\Valid()],
        ])->getForm();
        $form->submit(['i1' => ['title' => 'One'], 'i2' => ['title' => Track::REFUSED]]);

        self::assertSame(['[i2][title]'], self::refused($form));
    }

    public function testAViolationOfAnEntryReadThroughAGetterIsShownByItsField(): void
    {
        $this->validated();
        $record = new class(new ArrayCollection([$this->track(1, 'One'), $this->track(2, 'Two')])) {
            /** @param Collection<int, Track> $tracks */
            public function __construct(
                #[Assert\Valid]
                private readonly Collection $tracks,
            ) {}

            /** @return Collection<int, Track> */
            public function read(): Collection
            {
                return $this->tracks;
            }
        };
        $form = $this->tracks($record, [
            'getter' => static fn(object $album): Collection => $record->read(),
            'setter' => static function (): void {},
        ]);
        $form->submit(['tracks' => ['i1' => ['title' => 'One'], 'i2' => ['title' => Track::REFUSED]]]);

        self::assertSame(['[tracks][i2][title]'], self::refused($form));
    }

    public function testAViolationOfAnEntryOfAnArrayIsShownByItsField(): void
    {
        $this->validated();
        $refused = [new Assert\All([new Assert\NotIdenticalTo(Track::REFUSED)])];
        $record = (object) ['meta' => ['tags' => ['one', 'two'], 'words' => new \ArrayObject(['one', 'two'])]];
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $options = ['entry_type' => TextType::class, 'allow_add' => true];
        $builder->add(
            $builder
                ->create('meta', FormType::class, ['constraints' => [
                    new Assert\Collection(['tags' => $refused, 'words' => $refused]),
                ]])
                ->add('tags', CollectionType::class, $options)
                // Neither an array nor a Doctrine collection: its entries keep the record's keys.
                ->add('words', CollectionType::class, $options),
        );
        $form = $builder->getForm();

        $form->submit([
            'meta' => [
                'tags' => ['p1' => Track::REFUSED, 'p0' => 'one'],
                'words' => ['one', Track::REFUSED],
            ],
        ]);

        self::assertSame(['[meta][tags][p1]', '[meta][words][1]'], self::refused($form));
    }

    public function testAViolationOfAValueIsShownByItsField(): void
    {
        $this->validated();
        $record = new class {
            /** @var list<string> */
            #[Assert\All([new Assert\NotIdenticalTo(Track::REFUSED)])]
            public array $tags = ['one', 'two'];
        };
        $this->page->entity = $record;
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('tags', CollectionType::class, ['entry_type' => TextType::class, 'allow_add' => true])
            ->getForm();

        $form->submit(['tags' => ['p1' => Track::REFUSED, 'p0' => 'one', 'n1' => Track::REFUSED]]);

        self::assertSame(['[tags][p1]', '[tags][n1]'], self::refused($form));
    }

    public function testACollectionKeepsTheErrorMappingOfItsHost(): void
    {
        $this->validated();
        $album = new Album();
        $album->tracks->add($this->track(1, 'One'));
        $builder = $this->factory->createNamedBuilder('Album', FormType::class, $album, [
            'data_class' => Album::class,
            'error_mapping' => ['id' => 'tracks'],
        ])->add('tracks', CollectionType::class, [
            'entry_type' => TrackType::class,
            'allow_add' => true,
            'error_mapping' => ['.' => 'i1.title'],
        ]);
        $this->page->entity = $album;
        self::assertSame(['id' => 'tracks'], $builder->getForm()->getConfig()->getOption('error_mapping'));
        $mapping = static function (FormInterface $form): array {
            /** @var mixed $mapping */
            $mapping = $form->get('tracks')->getConfig()->getOption('error_mapping');
            self::assertInstanceOf(\ArrayObject::class, $mapping);

            return $mapping->getArrayCopy();
        };

        $form = $builder->getForm();
        $form->submit(['tracks' => ['i1' => ['title' => 'One'], 'n1' => ['title' => 'Two']]]);
        self::assertSame(['[0]' => 'i1', '[1]' => 'n1', '.' => 'i1.title'], $mapping($form));

        // Another form of the same builder, whose record holds one entry.
        $album->tracks->remove(1);
        $form = $builder->getForm();
        $form->submit(['tracks' => ['i1' => ['title' => 'One']]]);
        self::assertSame(['[0]' => 'i1', '.' => 'i1.title'], $mapping($form));
    }

    public function testTheErrorsOfAFormThatSharesNoDraftAreLeftToSymfony(): void
    {
        $this->validated();
        $album = new Album();
        $album->tracks->add($this->track(1, 'One'));
        $form = $this->tracks($album);
        $this->page->entity = new Album();
        $form->submit(['tracks' => ['i1' => ['title' => 'One']]]);
        /** @var mixed $mapping */
        $mapping = $form->get('tracks')->getConfig()->getOption('error_mapping');
        self::assertInstanceOf(\ArrayObject::class, $mapping);
        self::assertCount(0, $mapping);

        $this->extension = ($this->extensionFactory)(false);
        $this->validated();
        $form = $this->tracks($album);
        self::assertSame([], $form->get('tracks')->getConfig()->getOption('error_mapping'));
        $form->submit(['tracks' => [['title' => Track::REFUSED]]]);
        self::assertSame(['[tracks][0][title]'], self::refused($form));
    }

    public function testANewRecordsPlainArrayOfEntriesIsStoredAsAList(): void
    {
        $record = new class {
            /** @var array<array-key, Track>|null */
            public ?array $tracks = [];
        };

        $this->tracks($record)->submit(['tracks' => ['n1' => ['title' => 'One'], 'n2' => ['title' => 'Two']]]);
        self::assertSame([0, 1], array_keys($record->tracks ?? []));
        self::assertSame('Two', $record->tracks[1]->title ?? null);
    }

    public function testASavedSnapshotReadsTheEntriesOfACollectionEditedByReference(): void
    {
        $record = new class {
            /** @param Collection<int, string> $tracks */
            public function __construct(
                public Collection $tracks = new ArrayCollection(['one', 'two', 'three']),
            ) {}
        };
        $collection = $record->tracks;
        $this->page->page = PageContext::EDIT;
        $form = $this->tracks($record, ['entry_type' => TextType::class]);

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['tracks' => ['n1' => 'new', 'p2' => 'three', 'p0' => 'edited']]);
        });

        self::assertSame($collection, $record->tracks);
        self::assertSame([0 => 'edited', 2 => 'three', 3 => 'new'], $collection->toArray());
        self::assertSame(['n1', 'p2', 'p0'], $values['Album[tracks][__collection__]']);
        self::assertSame('edited', $values['Album[tracks][p0]']);
        self::assertSame('three', $values['Album[tracks][p2]']);
        self::assertSame('new', $values['Album[tracks][n1]']);
    }

    public function testACollectionItsFormTransformsIsLeftToItsTransformer(): void
    {
        $record = new class {
            /** @param Collection<int, string> $tracks */
            public function __construct(
                public Collection $tracks = new ArrayCollection(['one']),
            ) {}
        };
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Album', FormType::class, $record, [
            'data_class' => $record::class,
        ])->add('tracks', CollectionType::class, ['entry_type' => TextType::class, 'allow_add' => true]);
        $builder->get('tracks')->addModelTransformer(
            new CallbackTransformer(
                static fn(?Collection $tracks): array => $tracks?->toArray() ?? [],
                static fn(array $tracks): Collection => new ArrayCollection(array_values($tracks)),
            ),
        );

        $builder->getForm()->submit(['tracks' => ['p0' => 'one', 'n1' => 'two']]);

        self::assertSame(['one', 'two'], $record->tracks->toArray());
    }

    /** @return iterable<string, array{list<string>|Collection<int, string>, bool}> */
    public static function transformedCollections(): iterable
    {
        yield 'a plain list' => [['one'], true];
        yield 'a collection edited by reference' => [new ArrayCollection(['one']), true];
        yield 'a collection edited by value' => [new ArrayCollection(['one']), false];
    }

    /** @param list<string>|Collection<int, string> $tags */
    #[DataProvider('transformedCollections')]
    public function testASavedSnapshotReadsACollectionAsItsTransformersShowIt(
        array|Collection $tags,
        bool $byReference,
    ): void {
        $record = new class($tags) {
            /** @param list<string>|Collection<int, string> $tags */
            public function __construct(
                public array|Collection $tags,
            ) {}
        };
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record)->add(
            'tags',
            CollectionType::class,
            ['entry_type' => TextType::class, 'allow_add' => true, 'by_reference' => $byReference],
        );
        // The record stores the tags bare; the page shows them marked.
        $mark = static fn(string $tag): string => '#' . $tag;
        $strip = static fn(string $tag): string => substr($tag, 1);
        $builder->get('tags')->addModelTransformer(
            \is_array($record->tags)
                ? new CallbackTransformer(
                    static fn(?array $tags): array => array_map($mark, $tags ?? []),
                    static fn(array $tags): array => array_map($strip, $tags),
                )
                : new CallbackTransformer(
                    static fn(?Collection $tags): array => array_map($mark, $tags?->toArray() ?? []),
                    static fn(array $tags): Collection => new ArrayCollection(array_map($strip, array_values($tags))),
                ),
        );
        $form = $builder->getForm();

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['tags' => ['p0' => '#one', 'n1' => '#two']]);
        });

        self::assertSame(['one', 'two'], \is_array($record->tags) ? $record->tags : $record->tags->toArray());
        self::assertSame('#one', $values['Record[tags][p0]']);
        self::assertSame('#two', $values['Record[tags][n1]']);
    }

    public function testDoctrineKeepsTheRowsOfACollectionEditedByReference(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/Fixtures/Form'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = new EntityManager($connection, $configuration);
        new SchemaTool($em)->createSchema($em->getMetadataFactory()->getAllMetadata());
        $album = new Album();
        foreach (['First', 'Second'] as $title) {
            $album->tracks->add(new Track($album, $title));
        }
        $em->persist($album);
        $em->flush();
        $titles = static fn(): array => $connection->fetchAllKeyValue(
            'SELECT id, title FROM form_fixture_track ORDER BY id',
        );
        $save = function (array $tracks) use ($em): void {
            $em->clear();
            $album = $em->find(Album::class, 1);
            \assert($album instanceof Album);
            $this->tracks($album, ['entry_options' => [
                'empty_data' => static fn(FormInterface $entry): Track => new Track(
                    $album,
                    (string) $entry->get('title')->getData(),
                ),
            ]])->submit(['tracks' => $tracks]);
            $em->flush();
        };

        // Nothing changed: no row goes.
        $save(['i1' => ['title' => 'First'], 'i2' => ['title' => 'Second']]);
        self::assertSame([1 => 'First', 2 => 'Second'], $titles());

        $save(['i2' => ['title' => 'Edited'], 'n1' => ['title' => 'Added']]);
        self::assertSame([2 => 'Edited', 3 => 'Added'], $titles());
    }

    public function testAReopenedPlainListTakesTheKeysItsLastSaveRecorded(): void
    {
        $account = new Account(['ROLE_B', 'ROLE_C']);
        $this->page->entity = $account;
        $this->page->page = PageContext::EDIT;
        $build = fn(): FormInterface => $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('roles', CollectionType::class, ['entry_type' => TextType::class])->getForm();
        $this->listKeys = ['Account[roles]' => ['p1', 'nadded']];
        $form = $build();
        self::assertSame(['p1', 'nadded'], array_keys($form->get('roles')->all()));
        self::assertSame('ROLE_C', $form->get('roles')->get('nadded')->getData());
        // A list changed elsewhere since that save holds other entries: they keep their positions.
        $this->listKeys = ['Account[roles]' => ['p1']];
        $this->request->attributes->remove('_collaborate_list_keys');
        self::assertSame(['p0', 'p1'], array_keys($build()->get('roles')->all()));
    }

    public function testMultipleChoicesAndPlaintextCredentialFieldsAreHandledSafely(): void
    {
        $account = new Account();
        $this->page->entity = $account;
        $form = $this->factory
            ->createNamedBuilder('Account', FormType::class, $account, ['data_class' => Account::class])
            ->add('roles', ChoiceType::class, [
                'multiple' => true,
                'choices' => ['User' => 'ROLE_USER', 'Administrator' => 'ROLE_ADMIN'],
            ])
            ->add('password', TextType::class)
            ->add('apiKey', TextType::class)
            ->add('name', PasswordType::class)
            ->getForm();
        $scope = $this->scope($form->createView());
        self::assertArrayHasKey('Account[roles][]', $scope['fields']);
        self::assertArrayNotHasKey('Account[password]', $scope['fields']);
        self::assertArrayNotHasKey('Account[apiKey]', $scope['fields']);
        self::assertArrayNotHasKey('Account[name]', $scope['fields']);
    }

    public function testTheSensitiveFieldsAreConfigurable(): void
    {
        $this->extension = ($this->extensionFactory)(true, null, null, ['sensitive_fields' => ['Api_Key']]);
        $this->rebuild();
        $account = new Account();
        $this->page->entity = $account;
        $form = $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('password', TextType::class)->add('apiKey', TextType::class)->getForm();

        $fields = $this->scope($form->createView())['fields'];

        self::assertArrayHasKey('Account[password]', $fields);
        self::assertArrayNotHasKey('Account[apiKey]', $fields);
    }

    public function testCollectionRekeyingIsLimitedToTheMatchingEditorialForm(): void
    {
        $account = new Account(['ROLE_USER']);
        $this->page->entity = $account;
        $this->page->page = null;
        $form = $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('roles', CollectionType::class, ['entry_type' => TextType::class])->getForm();
        self::assertTrue($form->get('roles')->has('0'));
        $this->page->page = PageContext::EDIT;
        $other = new Account(['ROLE_ADMIN']);
        $form = $this->factory->createNamedBuilder('Account', FormType::class, $other, [
            'data_class' => Account::class,
        ])->add('roles', CollectionType::class, ['entry_type' => TextType::class])->getForm();
        self::assertTrue($form->get('roles')->has('0'));
        // The page shares the form of its own record only.
        self::assertArrayNotHasKey('data-collaborate', self::vars($form->createView(), 'attr'));
        $record = new \stdClass();
        $record->items = null;
        $this->page->entity = $record;
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('items', CollectionType::class, ['entry_type' => HiddenType::class, 'allow_add' => true])
            ->getForm();
        self::assertCount(0, $form->get('items'));
        $form->createView();
        // Entries held by neither an array nor a Doctrine collection keep the keys Symfony gives them.
        $record->items = new \ArrayObject(['a']);
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('items', CollectionType::class, ['entry_type' => HiddenType::class, 'allow_add' => true])
            ->getForm();
        self::assertSame(['0'], array_map(\strval(...), array_keys($form->get('items')->all())));
        $record->items = [];
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('items', CollectionType::class, ['entry_type' => HiddenType::class])
            ->getForm();
        $form->submit(['items' => ['unknown' => 'ignored']]);
        self::assertFalse($form->get('items')->has('unknown'));
    }

    public function testSavedSnapshotReadsPersistedPropertiesThroughModelTransformers(): void
    {
        $builder = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ]);
        $builder->add('title', TextType::class);
        $builder->get('title')->addModelTransformer(
            new CallbackTransformer(
                static fn($value) => strtoupper((string) $value),
                static fn($value) => strtolower((string) $value),
            ),
        );
        $form = $builder->getForm();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->expects($this->once())
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit(['title' => 'EDITOR']);
        $this->article->title = 'persisted';
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        self::assertSame('PERSISTED', $snapshot()['en:Article[title]']);
    }

    public function testSavedFrenchSnapshotCheckpointsWhatTheRecordHoldsNotWhatWasSubmitted(): void
    {
        $this->page->page = PageContext::EDIT;
        $this->request->setLocale('fr');
        $form = $this->form();
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $form->submit(['title' => 'Titre traduit']);
        // The save stores a value of its own (a listener deriving it, say): Gedmo leaves on the property what it
        // wrote to the French translation row, and the draft checkpoints that, so the record and the draft agree.
        $this->article->title = 'Titre dérivé';
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');
        self::assertSame('Titre dérivé', $snapshot()['fr:Article[title]']);
    }

    public function testNonSerializableMappedValuesAreExcludedFromTheGrant(): void
    {
        $record = new \stdClass();
        $record->when = new \DateTimeImmutable();
        $this->page->entity = $record;
        $form = $this->factory->createNamedBuilder('Record', FormType::class, $record)->add('when', FormType::class, [
            'compound' => false,
        ])->getForm();
        self::assertArrayNotHasKey('Record[when]', $this->scope($form->createView())['fields']);
    }

    public function testDisabledFeatureRegistersNoAdditionalFormHandlers(): void
    {
        $builder = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ]);
        $before = \count($builder->getEventDispatcher()->getListeners(FormEvents::PRE_SUBMIT));
        ($this->extensionFactory)(false)->buildForm($builder, []);
        ($this->extensionFactory)(true, null, null, [], false)->buildForm($builder, []);
        self::assertCount($before, $builder->getEventDispatcher()->getListeners(FormEvents::PRE_SUBMIT));
    }

    public function testTheClientConfigurationDefaults(): void
    {
        $this->extension = ($this->extensionFactory)(
            true,
            null,
            null,
            ['rich_text' => ['block_prefixes' => ['rich_text']]],
            true,
            new RecordIdentifier(),
            null,
            true,
            false,
        );
        $this->rebuild();

        self::assertSame(
            [
                'replayConnected' => 30_000,
                'replayDisconnected' => 5000,
                'joinRetry' => 12_000,
                'nextEditorGrace' => 10_000,
                'labelLength' => 255,
            ],
            $this->configuration($this->form()->createView())['config'],
        );
    }

    public function testTheConfiguredPositionFieldOrdersTheEntries(): void
    {
        $child = new Article();
        $child->id = 42;
        $this->article->children->add($child);
        foreach (['title' => false, 'rank' => true] as $field => $unordered) {
            $this->extension = ($this->extensionFactory)(true, null, null, ['position_field' => $field]);
            $this->rebuild();
            $form = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
                'data_class' => Article::class,
            ])->add('children', CollectionType::class, ['entry_type' => PositionedEntryType::class])->getForm();

            $fields = $this->scope($form->createView())['fields'];

            self::assertSame($unordered, $fields['Article[children][@i42]']['unordered'] ?? false);
        }
    }

    /** @param Options $options */
    private function sharedWithin(int $maxRequestBytes, array $options = []): bool
    {
        $this->extension = ($this->extensionFactory)(
            true,
            null,
            null,
            $options,
            true,
            new RecordIdentifier(),
            $this->access(true, $maxRequestBytes),
        );
        $this->rebuild();

        return \array_key_exists('data-collaborate', self::vars($this->form()->createView(), 'attr'));
    }

    public function testAFormIsSharedWhileItsGrantFitsARequestBesideAnUpdateAndAnEnvelope(): void
    {
        $this->page->page = PageContext::EDIT;
        $this->request->server->set('REQUEST_TIME_FLOAT', 1_761_900_000.5);
        $grant = \strlen($this->configuration($this->form()->createView())['grant']);

        // An update of 256 KiB by default, and 1 KiB for the rest of the request.
        self::assertTrue($this->sharedWithin($grant + 262_144 + 1024));
        self::assertFalse($this->sharedWithin($grant + 262_144 + 1023));
        self::assertTrue($this->sharedWithin($grant + 1000 + 1024, ['max_update_bytes' => 1000]));
        self::assertFalse($this->sharedWithin($grant + 1000 + 1023, ['max_update_bytes' => 1000]));
    }

    /** @param array<string, mixed> $options */
    private function articleWithATitleToChoose(array $options = []): FormInterface
    {
        return $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('title', ChoiceType::class, $options + ['choices' => ['Title' => 'Title', 'Other' => 'Other']])
            ->getForm();
    }

    public function testAGrantNamesTheChoicesItsPageOffers(): void
    {
        $this->page->page = PageContext::EDIT;
        $field = $this->scope($this->articleWithATitleToChoose()->createView())['fields']['en:Article[title]'];
        self::assertSame(['', 'Title', 'Other'], $field['options'] ?? null);

        $open = $this->articleWithATitleToChoose([OfferedChoices::OPEN => true]);
        self::assertArrayNotHasKey('options', $this->scope($open->createView())['fields']['en:Article[title]']);
    }

    /** Its scope is the submission's, and its choices are still its own. */
    public function testAPageShownAgainAfterAnErrorNamesItsChoices(): void
    {
        $this->page->page = PageContext::EDIT;
        $form = $this->articleWithATitleToChoose();
        $form->submit(['title' => 'Neither']);
        self::assertFalse($form->isValid());
        $field = $this->scope($form->createView())['fields']['en:Article[title]'];
        self::assertSame(['', 'Title', 'Other'], $field['options'] ?? null);
    }

    public function testTheOptionOfOpenChoicesIsThereWithoutDrafts(): void
    {
        $this->extension = ($this->extensionFactory)(false);
        $this->rebuild();
        $form = $this->articleWithATitleToChoose([OfferedChoices::OPEN => true]);
        self::assertTrue($form->get('title')->getConfig()->getOption(OfferedChoices::OPEN));
        self::assertFalse($form->getConfig()->getOption(OfferedChoices::OPEN));
        $this->expectException(InvalidOptionsException::class);
        $this->articleWithATitleToChoose([OfferedChoices::OPEN => 'yes']);
    }

    /** A form shared without its choices stays shared: they take the room there is. */
    public function testChoicesDoNotKeepAFormFromBeingShared(): void
    {
        $this->page->page = PageContext::EDIT;
        $this->request->server->set('REQUEST_TIME_FLOAT', 1_761_900_000.5);
        $bare = $this->articleWithATitleToChoose([OfferedChoices::OPEN => true]);
        $grant = \strlen($this->configuration($bare->createView())['grant']);
        $choices = ['choices' => ['Title' => 'Title', 'Long' => str_repeat('x', 1000)]];
        foreach ([1024 => false, 20_000 => true] as $more => $named) {
            $this->extension = ($this->extensionFactory)(
                true,
                null,
                null,
                [],
                true,
                new RecordIdentifier(),
                $this->access(true, $grant + 262_144 + $more),
            );
            $this->rebuild();
            $fields = $this->scope($this->articleWithATitleToChoose($choices)->createView())['fields'];
            self::assertSame($named, isset($fields['en:Article[title]']['options']));
        }
    }

    public function testAGrantHasRoomForSoManyChoicesAndNoMore(): void
    {
        /** @var mixed $drafts */
        $drafts = new \ReflectionProperty(CollaborateFormExtension::class, 'drafts')->getValue($this->extension);
        self::assertInstanceOf(FormDraft::class, $drafts);
        self::assertSame(262_144, $drafts->room([]));
        $field = ['type' => 'value', 'initial' => ''];
        // The JSON a grant of 2 MiB less an update holds, less what it says beside its fields.
        $limit = intdiv((2_097_152 - 262_144 - 1024) * 3, 4) - 4096;
        $fields = static fn(int $size): array => ['f' => ['initial' => str_repeat('x', max(0, $size))] + $field];
        $around = \strlen(json_encode($fields(0), \JSON_THROW_ON_ERROR));
        self::assertSame(1, $drafts->room($fields($limit - $around - 1)));
        self::assertSame(0, $drafts->room($fields($limit - $around)));
        self::assertSame(0, $drafts->room($fields($limit)));
    }

    public function testAGrantRecordsWhenItsPageWasRequested(): void
    {
        $this->request->server->set('REQUEST_TIME_FLOAT', '1761900000.5');
        self::assertSame(1_761_900_000.5, $this->scope($this->form()->createView())['requestedAt'] ?? null);

        $this->request->server->remove('REQUEST_TIME_FLOAT');
        $before = microtime(true);
        $requestedAt = $this->scope($this->form()->createView())['requestedAt'] ?? null;
        self::assertIsFloat($requestedAt);
        self::assertGreaterThanOrEqual($before, $requestedAt);
        self::assertLessThanOrEqual(microtime(true), $requestedAt);
    }

    public function testAnEntryKeepsTheKeyItsDraftGaveIt(): void
    {
        $child = new Article();
        $child->id = 42;
        $this->article->children->add($child);
        $this->page->page = PageContext::EDIT;
        $this->aliases = ['Article[children]' => ['42' => 'nadded']];

        $form = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, [
                'data_class' => Article::class,
            ])
            ->add('children', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => ['data_class' => Article::class],
            ])
            ->getForm();

        self::assertSame(['nadded'], array_keys($form->get('children')->all()));
    }

    public function testAListThatIsNoCollectionKeepsItsKeys(): void
    {
        $record = (object) ['pair' => ['first', 'second']];
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder->add($builder->create('pair', FormType::class)->add('0', TextType::class)->add('1', TextType::class));

        $form = $builder->getForm();

        self::assertSame('first', $form->get('pair')->get('0')->getData());
        self::assertSame('second', $form->get('pair')->get('1')->getData());
    }

    public function testASubmittedListFollowsTheSubmittedOrderPastUnknownEntries(): void
    {
        $account = new Account(['ROLE_USER', 'ROLE_ADMIN']);
        $this->page->entity = $account;
        $this->page->page = PageContext::EDIT;
        $form = $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('roles', CollectionType::class, ['entry_type' => TextType::class])->getForm();

        $form->submit(['roles' => ['unknown' => 'ROLE_EDITOR', 'p1' => 'ROLE_ADMIN', 'p0' => 'ROLE_USER']]);

        self::assertSame(['p1', 'p0'], array_keys($form->get('roles')->all()));
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $account->roles);
    }

    public function testADisabledEntryAddedToAListDoesNotEnterIt(): void
    {
        $account = new Account(['ROLE_USER']);
        $this->page->entity = $account;
        $this->page->page = PageContext::EDIT;
        $form = $this->factory
            ->createNamedBuilder('Account', FormType::class, $account, [
                'data_class' => Account::class,
            ])
            ->add('roles', CollectionType::class, [
                'entry_type' => TextType::class,
                'entry_options' => ['disabled' => true],
                'allow_add' => true,
            ])
            ->getForm();

        $form->submit(['roles' => ['p0' => 'ROLE_ADMIN', 'added' => 'ROLE_EDITOR']]);

        self::assertSame(['ROLE_USER'], $account->roles);
    }

    public function testItsListenersRunAroundTheFormComponentsOwn(): void
    {
        $dispatcher = new EventDispatcher();
        $this->extension->buildForm(new FormBuilder('Article', null, $dispatcher, $this->factory), []);
        $priorities = [];
        foreach ($dispatcher->getListeners() as $event => $listeners) {
            foreach ($listeners as $listener) {
                $priorities[$event][] = $dispatcher->getListenerPriority($event, $listener);
            }
        }

        // Collections are rekeyed before ResizeFormListener (0) and the host's listeners build their entries,
        // and reordered after it resizes them (PRE_SUBMIT 0, SUBMIT 50); a signed submission takes the save
        // lock before any other listener reads it.
        self::assertSame(
            [
                FormEvents::PRE_SET_DATA => [512],
                FormEvents::PRE_SUBMIT => [2048, -1024],
                FormEvents::SUBMIT => [-1024],
                // Before Symfony validates the form (0).
                FormEvents::POST_SUBMIT => [1],
            ],
            $priorities,
        );
    }

    public function testAControlShowingOtherDataThanItsPropertyIsDescribedAsShown(): void
    {
        $form = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ])->add('title', TextType::class, ['data' => 'Shown'])->getForm();

        self::assertSame('Shown', $this->scope($form->createView())['fields']['en:Article[title]']['initial']);
    }

    public function testUnmappedAndDisabledControlsStayOutOfTheSchema(): void
    {
        $form = $this->factory
            ->createNamedBuilder('Article', FormType::class, $this->article, ['data_class' => Article::class])
            ->add('token', HiddenType::class, ['mapped' => false])
            ->add('title', TextType::class)
            ->add('body', TextType::class, ['disabled' => true])
            ->add('note', TextType::class, ['mapped' => false])
            ->getForm();

        self::assertSame(['en:Article[title]'], array_keys($this->scope($form->createView())['fields']));
    }

    public function testAPrototypeDescribesTheFieldsOfTheEntriesAPageAdds(): void
    {
        $form = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ])->add('children', CollectionType::class, [
            'entry_type' => PositionedEntryType::class,
            'allow_add' => true,
        ])->getForm();

        $fields = $this->scope($form->createView())['fields'];

        self::assertSame(
            'Article[children][__name__][title]',
            $fields['en:Article[children][__name__][title]']['formName'] ?? null,
        );
        $record = (object) ['items' => []];
        $this->page->entity = $record;
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('items', CollectionType::class, ['entry_type' => HiddenType::class, 'allow_add' => true])
            ->getForm();

        // A hidden entry has no value of its own in the draft: only its membership.
        self::assertSame(
            ['Record[items][__collection__]', 'Record[items][__member__]'],
            array_keys($this->scope($form->createView())['fields']),
        );
    }

    /** @param callable(string): void $submit */
    private function snapshot(FormInterface $form, callable $submit): array
    {
        $configuration = $this->configuration($form->createView());
        $this->request->request->set('_collaborate_grant', $configuration['grant']);
        $this->save
            ->method('begin')
            ->willReturnCallback(static function (
                Request $request,
                array $scope,
                array $current,
                string $actor,
                ?\Closure $snapshot = null,
            ): void {
                // As DraftSave::begin() keeps it for completed().
                $request->attributes->set('_collaborate_snapshot', $snapshot);
            });
        $submit($configuration['grant']);
        /** @var callable(): array<string, mixed> $snapshot */
        $snapshot = $this->request->attributes->get('_collaborate_snapshot');

        return $snapshot();
    }

    public function testASavedSnapshotReadsAnArrayPropertyAndKeepsTheShownValueOfAnEmptyObject(): void
    {
        $record = (object) ['meta' => ['note' => 'saved'], 'tag' => null];
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder->add($builder->create('meta', FormType::class)->add('note', TextType::class));
        $builder
            ->get('meta')
            ->get('note')
            ->addModelTransformer(
                new CallbackTransformer(
                    static fn(mixed $value): mixed => $value,
                    static fn(mixed $value): string => strtolower((string) $value),
                ),
            );
        $builder->add($builder->create('tag', FormType::class, [
            'data_class' => Tag::class,
            'empty_data' => null,
            'required' => false,
        ])->add('name', TextType::class));
        $form = $builder->getForm();

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['meta' => ['note' => 'EDITED'], 'tag' => ['name' => '']]);
        });

        // The saved array holds what the model transformer stored.
        self::assertSame('edited', $values['Record[meta][note]']);
        self::assertNull($record->tag);
        self::assertSame('', $values['Record[tag][name]']);
    }

    public function testASavedSnapshotReadsAListPropertyAsItsFormTransformsIt(): void
    {
        $record = (object) ['pair' => ['x']];
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder->add($builder->create('pair', FormType::class)->add('0', TextType::class));
        // The record stores its entries in capitals.
        $builder->get('pair')->addViewTransformer(
            new CallbackTransformer(
                static fn(mixed $value): mixed => $value,
                static fn(array $value): array => array_map(strtoupper(...), $value),
            ),
        );
        $form = $builder->getForm();

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['pair' => ['0' => 'a']]);
        });

        self::assertSame(['A'], $record->pair);
        self::assertSame('A', $values['Record[pair][0]']);
    }

    public function testASavedSnapshotReadsThePropertyThroughViewTransformers(): void
    {
        $builder = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ]);
        $builder->add('title', TextType::class);
        $builder->get('title')->addViewTransformer(
            new CallbackTransformer(
                static fn(mixed $value): string => strtoupper((string) $value),
                static fn(mixed $value): string => strtolower((string) $value),
            ),
        );
        $form = $builder->getForm();

        $values = $this->snapshot($form, function () use ($form): void {
            $form->submit(['title' => 'EDITOR']);
            $this->article->title = 'persisted';
        });

        self::assertSame('PERSISTED', $values['en:Article[title]']);
    }

    public function testASavedSnapshotReadsAScalarAsTheStringItsControlShows(): void
    {
        $record = new class {
            /** @var list<string> */
            public array $roles = ['ROLE_USER'];
            public int $count = 3;
            public bool $flag = true;
        };
        $this->page->entity = $record;
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record, [
                'data_class' => $record::class,
            ])
            ->add('roles', ChoiceType::class, ['multiple' => true, 'choices' => ['User' => 'ROLE_USER']])
            ->add('count', FormType::class, ['compound' => false])
            ->add('flag', TextType::class)
            ->getForm();

        $fields = $this->scope($form->createView())['fields'];

        self::assertSame(
            [
                'type' => 'value',
                'initial' => ['ROLE_USER'],
                'formName' => 'Record[roles][]',
                'options' => ['ROLE_USER'],
            ],
            $fields['Record[roles][]'],
        );
        self::assertSame('text', $fields['Record[flag]']['type']);
        // The saved record is read from its properties, and a control without transformers shows any scalar as a
        // string: another type would be a conflict with the page that opens the record.
        $this->page->page = PageContext::EDIT;
        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['roles' => ['ROLE_USER'], 'count' => '4', 'flag' => '1']);
        });
        self::assertSame('4', $values['Record[count]']);
        self::assertSame('1', $values['Record[flag]']);
        self::assertSame(['ROLE_USER'], $values['Record[roles][]']);
        $reopened = $this->factory->createNamedBuilder('Record', FormType::class, $record, [
            'data_class' => $record::class,
        ])->add('count', FormType::class, ['compound' => false])->getForm();
        self::assertSame(
            $values['Record[count]'],
            $this->scope($reopened->createView())['fields']['Record[count]']['initial'],
        );
    }

    public function testASavedSnapshotReadsAFieldThroughItsGetter(): void
    {
        // The setter stores what it is given in capitals, under a name of its own.
        $record = new Track(title: 'old');
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record, [
                'data_class' => $record::class,
            ])
            ->add('note', TextType::class, [
                'getter' => static fn(Track $track): string => $track->title,
                'setter' => static function (Track $track, ?string $value): void {
                    $track->title = strtoupper((string) $value);
                },
            ])
            ->getForm();

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['note' => 'new']);
        });

        self::assertSame('NEW', $values['Record[note]']);
    }

    public function testASavedSnapshotGivesAGetterTheFormOfItsField(): void
    {
        $track = $this->track(1, 'Title');
        $this->page->entity = $track;
        $this->page->page = PageContext::EDIT;
        $form = $this->factory
            ->createNamedBuilder('Track', FormType::class, $track, ['data_class' => Track::class])
            ->add('title', TextType::class, [
                'getter' => static fn(Track $track, FormInterface $title): string => (
                    $title->getRoot()->getName() . ': ' . $track->title
                ),
                'setter' => static function (Track $track, ?string $value): void {
                    $track->title = substr((string) $value, \strlen('Track: '));
                },
            ])
            ->getForm();
        $title = $form->get('title');

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['title' => 'Track: Edited']);
        });

        self::assertSame('Edited', $track->title);
        self::assertSame('Track: Edited', $values['Track[title]']);
        self::assertSame(['title' => $title], $form->all());
    }

    public function testASavedSnapshotReadsTheFieldsOfACustomDataMapper(): void
    {
        $record = new Track(title: '3 EUR');
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder
            ->add('value', TextType::class)
            ->add('internal', TextType::class, ['disabled' => true])
            ->add($builder->create('group', FormType::class, [
                'inherit_data' => true,
            ])->add('currency', TextType::class))
            ->setDataMapper(new class implements DataMapperInterface {
                public function mapDataToForms(mixed $viewData, \Traversable $forms): void
                {
                    $forms = iterator_to_array($forms);
                    \assert($viewData instanceof Track);
                    [$value, $currency] = explode(' ', $viewData->title);
                    $forms['value']->setData($value);
                    $forms['currency']->setData($currency);
                    $forms['internal']->setData($viewData->title);
                }

                public function mapFormsToData(\Traversable $forms, mixed &$viewData): void
                {
                    $forms = iterator_to_array($forms);
                    \assert($viewData instanceof Track);
                    $viewData->title =
                        (string) $forms['value']->getData() . ' ' . strtoupper((string) $forms['currency']->getData());
                }
            });
        $form = $builder->getForm();

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['value' => '5', 'group' => ['currency' => 'usd']]);
        });

        self::assertSame('5 USD', $record->title);
        self::assertSame(['Record[value]' => '5', 'Record[group][currency]' => 'USD'], $values);
    }

    public function testATextControlShowsTheNumberOfItsTransformerAsAString(): void
    {
        $record = new class {
            public string $year = '2026';
            public string $ratio = '1.5';
        };
        $this->page->entity = $record;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record)->add(
            'year',
            TextType::class,
        )->add('ratio', TextType::class);
        $builder->get('year')->addViewTransformer(new CallbackTransformer(intval(...), strval(...)));
        $builder->get('ratio')->addViewTransformer(new CallbackTransformer(floatval(...), strval(...)));

        $fields = $this->scope($builder->getForm()->createView())['fields'];

        self::assertSame('2026', $fields['Record[year]']['initial']);
        self::assertSame('1.5', $fields['Record[ratio]']['initial']);
    }

    public function testASavedSnapshotAppliesAFieldsTransformersInTheirOrder(): void
    {
        $record = new Track(title: 'old');
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record)->add(
            'title',
            TextType::class,
        );
        $mark = static fn(string $mark): CallbackTransformer => new CallbackTransformer(
            static fn(mixed $value): string => (string) $value . $mark,
            static fn(mixed $value): string => str_replace($mark, '', (string) $value),
        );
        $builder->get('title')->addModelTransformer($mark('1'), true)->addModelTransformer($mark('2'), true);
        $builder->get('title')->addViewTransformer($mark('3'))->addViewTransformer($mark('4'));
        $form = $builder->getForm();
        self::assertSame('old1234', $form->get('title')->getViewData());

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['title' => 'new1234']);
        });

        self::assertSame('new', $record->title);
        self::assertSame('new1234', $values['Record[title]']);
    }

    public function testASavedSnapshotReadsAGroupsFieldOfTheSameNameFromItsOwnProperty(): void
    {
        $record = new class {
            public string $title = 'Title';
            public string $subtitle = 'Subtitle';
        };
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record);
        $builder->add('text', TextType::class, [
            'property_path' => 'title',
        ])->add($builder->create('group', FormType::class, ['inherit_data' => true])->add('text', TextType::class, [
            'property_path' => 'subtitle',
        ]))->add('save', SubmitType::class);
        $form = $builder->getForm();

        $values = $this->snapshot($form, static function () use ($form): void {
            $form->submit(['text' => 'One', 'group' => ['text' => 'Two']]);
        });

        self::assertSame(['Record[text]' => 'One', 'Record[group][text]' => 'Two'], $values);
    }

    public function testASavedSnapshotDoesNotTransformAFieldLeftOutOfTheDraft(): void
    {
        $record = new class {
            public string $title = 'Title';
            public string $secret = 'kept';
        };
        $this->page->entity = $record;
        $this->page->page = PageContext::EDIT;
        $builder = $this->factory->createNamedBuilder('Record', FormType::class, $record)->add(
            'title',
            TextType::class,
        )->add('secret', HiddenType::class);
        $shown = true;
        $builder->get('secret')->addModelTransformer(
            new CallbackTransformer(
                static function (mixed $value) use (&$shown): mixed {
                    return $shown ? $value : throw new \LogicException('Read for a draft it is no part of.');
                },
                static fn(mixed $value): mixed => $value,
            ),
        );
        $form = $builder->getForm();

        $values = $this->snapshot($form, static function () use ($form, &$shown): void {
            $form->submit(['title' => 'New', 'secret' => 'kept']);
            $shown = false;
        });

        self::assertSame(['Record[title]' => 'New'], $values);
    }

    public function testAnEntryWhoseIdIsNoFormKeyIsKeyedByItsPositionOrItsHash(): void
    {
        $record = (object) ['items' => [(object) ['id' => 1.5], (object) ['id' => "abc\n"]]];
        $this->page->entity = $record;

        $form = $this->factory
            ->createNamedBuilder('Record', FormType::class, $record)
            ->add('items', CollectionType::class, [
                'entry_type' => FormType::class,
                'entry_options' => ['compound' => false],
            ])
            ->getForm();

        self::assertSame(['p0', 'h' . hash('sha256', "abc\n")], array_keys($form->get('items')->all()));
    }

    public function testANewPageReadsNoSavedListKeys(): void
    {
        $account = new Account(['ROLE_B', 'ROLE_C']);
        $this->page->entity = $account;
        $this->listKeys = ['Account[roles]' => ['p1', 'nadded']];

        $form = $this->factory->createNamedBuilder('Account', FormType::class, $account, [
            'data_class' => Account::class,
        ])->add('roles', CollectionType::class, ['entry_type' => TextType::class])->getForm();

        self::assertSame(['p0', 'p1'], array_keys($form->get('roles')->all()));
    }

    public function testOnlyTheRootFormCarriesTheDraft(): void
    {
        $builder = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
        ]);
        $builder->add($builder->create('details', FormType::class, [
            'inherit_data' => true,
        ])->add('title', TextType::class));

        $view = $builder->getForm()->createView();

        self::assertArrayHasKey('data-collaborate', self::vars($view, 'attr'));
        self::assertArrayNotHasKey('data-collaborate', self::vars($view->children['details'], 'attr'));
    }

    public function testANewFormKeepsTheQueryOfItsAction(): void
    {
        $view = $this->factory->createNamedBuilder('Article', FormType::class, $this->article, [
            'data_class' => Article::class,
            'action' => '/admin/article/new?next=/a?b',
        ])->add('title', TextType::class)->getForm()->createView();

        $query = [];
        parse_str((string) parse_url((string) $view->vars['action'], \PHP_URL_QUERY), $query);
        self::assertSame('/a?b', $query['next'] ?? null);
        self::assertSame($this->scope($view)['draft'], $query['draft'] ?? null);
    }
}
