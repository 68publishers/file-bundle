<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Tests\Storage\Manipulator;

use Tester\Assert;
use LogicException;
use Nette\Neon\Neon;
use ReflectionClass;
use ReflectionMethod;
use Nette\Http\Request;
use Nette\Http\Session;
use ReflectionProperty;
use Tester\Environment;
use Nette\Http\Response;
use Nette\Security\User;
use Nette\Http\UrlScript;
use Nette\Http\FileUpload;
use League\Flysystem\Filesystem;
use League\Flysystem\MountManager;
use Intervention\Image\ImageManager;
use Nette\Caching\Storages\MemoryStorage;
use Symfony\Component\Translation\Translator;
use SixtyEightPublishers\FileStorage\FileInfo;
use SixtyEightPublishers\FileStorage\PathInfo;
use SixtyEightPublishers\FileStorage\FileStorage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use SixtyEightPublishers\FileStorage\Config\Config;
use Nette\Localization\Translator as NetteTranslator;
use SixtyEightPublishers\NotificationBundle\Notifier;
use Symfony\Component\Translation\Loader\ArrayLoader;
use SixtyEightPublishers\FileBundle\Entity\Basic\File;
use Symfony\Component\EventDispatcher\EventDispatcher;
use SixtyEightPublishers\FileStorage\FileStorageProvider;
use SixtyEightPublishers\ImageStorage\Config\ImageLimits;
use SixtyEightPublishers\FileBundle\Event\FileUploadEvent;
use SixtyEightPublishers\FileStorage\FileStorageInterface;
use SixtyEightPublishers\FileBundle\Event\UploadErrorEvent;
use SixtyEightPublishers\FileBundle\Storage\Options\Options;
use SixtyEightPublishers\NotificationBundle\INotifierFactory;
use SixtyEightPublishers\FileStorage\Persistence\FilePersister;
use SixtyEightPublishers\ImageStorage\Resource\ResourceFactory;
use SixtyEightPublishers\FileBundle\Exception\ExceptionInterface;
use SixtyEightPublishers\FileStorage\LinkGenerator\LinkGenerator;
use SixtyEightPublishers\ImageStorage\Config\Config as ImageConfig;
use SixtyEightPublishers\FileBundle\Exception\TranslatableException;
use SixtyEightPublishers\NotificationBundle\Storage\StorageProvider;
use SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl;
use SixtyEightPublishers\ImageStorage\Modifier\Facade\ModifierFacade;
use SixtyEightPublishers\NotificationBundle\Notification\Notification;
use SixtyEightPublishers\FileBundle\Exception\FileManipulationException;
use SixtyEightPublishers\DoctrinePersistence\TransactionFactoryInterface;
use SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException;
use SixtyEightPublishers\FileBundle\EntityFactory\FileEntityFactoryInterface;
use SixtyEightPublishers\FileBundle\Storage\Manipulator\Save\SaveManipulator;
use SixtyEightPublishers\NotificationBundle\Notification\NotificationBuilder;
use SixtyEightPublishers\FileBundle\EventSubscriber\NotificationEventSubscriber;
use SixtyEightPublishers\FileBundle\FileStorageResolver\FileStorageResolverInterface;
use SixtyEightPublishers\FileBundle\ResourceMetadata\ResourceMetadataFactoryInterface;
use SixtyEightPublishers\FileBundle\Bridge\ImageStorage\Storage\Manipulator\Rotation\RotationManipulator;

require __DIR__ . '/../../bootstrap.php';

# image-storage is a dev dependency, the limits exist since 2.1 (gated by the class, not by a version)
if (!class_exists(ImageLimitExceededException::class)) {
	Environment::skip('68publishers/image-storage with ImageLimitExceededException (2.1+) is required.');
}

# an image storage with the real resource factory of image-storage, the image is refused by the limits before it is decoded
function createStorage(ImageLimits $limits): FileStorageInterface
{
	# image-storage reads sources from the mount `source://`
	$filesystem = new MountManager([
		'source' => new Filesystem(new LocalFilesystemAdapter(TEMP_PATH . '/source')),
		'cache' => new Filesystem(new LocalFilesystemAdapter(TEMP_PATH . '/cache')),
	]);
	$config = new ImageConfig([]);
	$resourceFactory = new ResourceFactory(
		$filesystem,
		new ImageManager(['driver' => 'gd']),
		(new ReflectionClass(ModifierFacade::class))->newInstanceWithoutConstructor(),
		$config,
		$limits,
	);

	return new FileStorage('images', new Config([]), $resourceFactory, new LinkGenerator($config), new FilePersister($filesystem));
}

function createManipulator(FileStorageInterface $storage): SaveManipulator
{
	$manipulator = new SaveManipulator(
		new class($storage) implements FileStorageResolverInterface {
			public function __construct(private FileStorageInterface $storage)
			{
			}

			public function resolve(FileUpload $fileUpload): FileStorageInterface
			{
				return $this->storage;
			}
		},
		new class implements FileEntityFactoryInterface {
			public function create(\SixtyEightPublishers\FileStorage\FileInfoInterface $fileInfo): \SixtyEightPublishers\FileBundle\Entity\FileInterface
			{
				throw new LogicException('Not reached.');
			}
		},
		new class implements ResourceMetadataFactoryInterface {
			public function create(\SixtyEightPublishers\FileStorage\Resource\ResourceInterface $resource): array
			{
				return [];
			}
		},
		createTransactionFactory(),
	);
	$manipulator->setEventDispatcher(new EventDispatcher());

	return $manipulator;
}

function createTransactionFactory(): TransactionFactoryInterface
{
	return new class implements TransactionFactoryInterface {
		public function create(callable $callback, iterable $arguments = []): \SixtyEightPublishers\DoctrinePersistence\TransactionInterface
		{
			throw new LogicException('Not reached.');
		}
	};
}

# only the header is read by the limits, CRC and image data are not needed
function createPngContent(int $width, int $height): string
{
	return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00" . pack('N', 0);
}

function createPng(int $width, int $height): FileUpload
{
	$file = tempnam(TEMP_PATH, 'upload');
	file_put_contents($file, createPngContent($width, $height));

	return new FileUpload(['name' => 'image.png', 'size' => filesize($file), 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK]);
}

function assertLimitError(FileManipulationException $e, string $limit, int $actual, int $allowed): void
{
	# NotificationEventSubscriber translates the previous TranslatableException
	$translatable = $e->getPrevious();

	Assert::type(TranslatableException::class, $translatable);
	assert($translatable instanceof TranslatableException);
	Assert::same('image_limit_exceeded.' . $limit, $translatable->getMessage());
	Assert::same($actual, $translatable->getArgs()['actual']);
	Assert::same($allowed, $translatable->getArgs()['allowed']);
	Assert::type(ImageLimitExceededException::class, $translatable->getPrevious());
}

# a translator like in applications (contributte/translation): the domain is the part of the message before the first dot
function createTranslator(string $lang): NetteTranslator
{
	$translator = new Translator($lang);
	$translator->addLoader('array', new ArrayLoader());

	foreach (glob(__DIR__ . '/../../../src/translations/*.' . $lang . '.neon') as $file) {
		$translator->addResource('array', Neon::decode((string) file_get_contents($file)), $lang, basename($file, '.' . $lang . '.neon'));
	}

	return new class($translator) implements NetteTranslator {
		public function __construct(private Translator $translator)
		{
		}

		public function translate($message, ...$parameters): string
		{
			[$domain, $id] = explode('.', (string) $message, 2);
			$args = [];

			foreach ($parameters[0] ?? [] as $name => $value) {
				$args['%' . $name . '%'] = $value;
			}

			return $this->translator->trans($id, $args, $domain);
		}
	};
}

# the text of the error notification of NotificationEventSubscriber (the real notifier with the default prefix)
function renderErrorNotification(string $lang, string $base, ExceptionInterface $e): string
{
	$notifier = new Notifier(
		NULL,
		new StorageProvider(new Session(new Request(new UrlScript('http://localhost/')), new Response()), new MemoryStorage()),
		(new ReflectionClass(User::class))->newInstanceWithoutConstructor(),
	);
	$subscriber = (new ReflectionClass(NotificationEventSubscriber::class))->newInstanceWithoutConstructor();
	(new ReflectionProperty($subscriber, 'notifierFactory'))->setValue($subscriber, new class($notifier) implements INotifierFactory {
		public function __construct(private Notifier $notifier)
		{
		}

		public function create(?string $prefix = NULL): Notifier
		{
			return new Notifier($prefix, ...(fn (): array => [$this->provider, $this->user])->call($this->notifier));
		}
	});

	$builder = (new ReflectionMethod($subscriber, 'createErrorNotificationBuilder'))->invoke($subscriber, $base, $e);
	assert($builder instanceof NotificationBuilder);

	return $builder->schedule(Notification::ENDPOINT_TOASTR)->renderMessage(createTranslator($lang));
}

test('An image over a limit is refused with a translatable message', static function (): void {
	$cases = [
		[new ImageLimits(maxWidth: 10), 20, 5, ImageLimitExceededException::LIMIT_WIDTH, 20, 10],
		[new ImageLimits(maxHeight: 10), 5, 20, ImageLimitExceededException::LIMIT_HEIGHT, 20, 10],
		[new ImageLimits(maxPixels: 99), 10, 10, ImageLimitExceededException::LIMIT_PIXELS, 100, 99],
	];

	foreach ($cases as [$limits, $width, $height, $limit, $actual, $allowed]) {
		$manipulator = createManipulator(createStorage($limits));
		$e = Assert::exception(static fn () => $manipulator->manipulate(new Options([]), createPng($width, $height)), FileManipulationException::class);
		assertLimitError($e, $limit, $actual, $allowed);
	}
});

test('Rotation of a stored image over a limit fails with a translatable message', static function (): void {
	$name = 'image-' . uniqid();
	@mkdir(TEMP_PATH . '/source/rotation', 0777, TRUE);
	file_put_contents(TEMP_PATH . '/source/rotation/' . $name . '.png', createPngContent(20, 5));

	$storage = createStorage(new ImageLimits(maxWidth: 10));
	$file = new File(new FileInfo(new LinkGenerator(new ImageConfig([])), new PathInfo('rotation', $name, 'png'), 'images'));
	$manipulator = new RotationManipulator(new FileStorageProvider($storage, []), createTransactionFactory());
	$manipulator->setEventDispatcher(new EventDispatcher());

	$e = Assert::exception(static fn () => $manipulator->manipulate(new Options([]), $file, 90), FileManipulationException::class);
	assertLimitError($e, ImageLimitExceededException::LIMIT_WIDTH, 20, 10);
});

test('Every limit has a message in every language', static function (): void {
	$limits = array_filter((new ReflectionClass(ImageLimitExceededException::class))->getConstants(), static fn (string $name): bool => str_starts_with($name, 'LIMIT_'), ARRAY_FILTER_USE_KEY);
	Assert::count(4, $limits);

	foreach (['en', 'cs'] as $lang) {
		foreach ($limits as $limit) {
			$message = createTranslator($lang)->translate('SixtyEightPublishers_FileBundle_Control_FileManager_FileManagerControl.message.image_limit_exceeded.' . $limit, ['actual' => 1234, 'allowed' => 567]);

			Assert::contains('1234', $message);
			Assert::contains('567', $message);
			Assert::notContains('%', $message);
		}
	}
});

test('NotificationEventSubscriber shows the message of a limit for uploads and all actions', static function (): void {
	$limitError = FileManipulationException::error('x', 0, new TranslatableException('image_limit_exceeded.max_width', ['actual' => 20, 'allowed' => 10]));
	$otherError = FileManipulationException::error('x', 0, new TranslatableException('strict_dimensions_validator', ['width' => 1, 'height' => 2, 'allowed' => '3x4']));

	# custom actions of applications have no own translations of the limits
	foreach (['upload_error', 'action_error.rotate_left', 'action_error.custom_action'] as $base) {
		Assert::same('Image is 20 pixels wide, the maximum is 10 pixels.', renderErrorNotification('en', $base, $limitError));
		Assert::same('Obrázek má šířku 20 pixelů, maximální šířka je 10 pixelů.', renderErrorNotification('cs', $base, $limitError));
	}

	# other translatable errors keep the messages of the upload / action
	Assert::same('Uploaded image is 1x2 but allowed dimensions are 3x4 only.', renderErrorNotification('en', 'upload_error', $otherError));
});

test('Upload of an image over a limit is an upload error (406) with the message of the limit', static function (): void {
	$dispatcher = new EventDispatcher();
	$manipulator = createManipulator(createStorage(new ImageLimits(maxWidth: 10)));
	$errors = [];

	$dispatcher->addListener(FileUploadEvent::NAME, static function (FileUploadEvent $event) use ($manipulator): void {
		$manipulator->manipulate(new Options([]), $event->getFileUpload());
	});
	$dispatcher->addListener(UploadErrorEvent::NAME, static function (UploadErrorEvent $event) use (&$errors): void {
		$errors[] = $event->getException();
	});

	$response = new Response();
	$control = new DropZoneControl(new Request(new UrlScript('http://localhost/'), [], ['file' => createPng(20, 5)], method: 'POST'), $response);
	$control->setEventDispatcher($dispatcher);
	$control->handleUpload();

	Assert::same(406, $response->getCode());
	Assert::count(1, $errors);
	# NotificationEventSubscriber translates the previous TranslatableException
	Assert::type(TranslatableException::class, $errors[0]->getPrevious());
	Assert::same('image_limit_exceeded.max_width', $errors[0]->getPrevious()->getMessage());
	Assert::same('Image is 20 pixels wide, the maximum is 10 pixels.', renderErrorNotification('en', 'upload_error', $errors[0]));
});
