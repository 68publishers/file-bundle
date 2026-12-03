<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Tests\Control\DropZone;

use Tester\Assert;
use LogicException;
use ReflectionMethod;
use Nette\Http\Request;
use Nette\Http\Session;
use Nette\Http\Response;
use ReflectionParameter;
use Nette\Http\UrlScript;
use Nette\Http\FileUpload;
use Nette\Application\UI\Presenter;
use Nette\Application\BadRequestException;
use Nette\Application\UI\BadSignalException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use SixtyEightPublishers\FileBundle\Event\FileUploadEvent;
use SixtyEightPublishers\FileBundle\Event\UploadErrorEvent;
use SixtyEightPublishers\FileBundle\Exception\UploadException;
use SixtyEightPublishers\FileBundle\Event\UploadCompletedEvent;
use SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl;

require __DIR__ . '/../../bootstrap.php';

function createControl(EventDispatcher $dispatcher, array $files = [], string $method = 'POST'): DropZoneControl
{
	$control = new DropZoneControl(new Request(new UrlScript('http://localhost/'), [], $files, method: $method), new Response());
	$control->setEventDispatcher($dispatcher);

	return $control;
}


/**
 * A presenter with the HTTP request (`_nss`: the same-site cookie of Nette, signals without it are rejected as cross-site
 * before the handler) and the session. nette/application 3.1 has `context`, `presenterFactory` and `router` before the HTTP services,
 * 3.2 doesn't have `context`.
 */
function createPresenter(): Presenter
{
	$presenter = new class extends Presenter {
	};
	$httpRequest = new Request(new UrlScript('http://localhost/'), cookies: ['_nss' => '1'], method: 'POST');
	$primary = [
		'context' => NULL,
		'presenterFactory' => NULL,
		'router' => NULL,
		'httpRequest' => $httpRequest,
		'httpResponse' => new Response(),
		'session' => new Session($httpRequest, new Response()),
	];
	$parameters = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod(Presenter::class, 'injectPrimary'))->getParameters());
	$presenter->injectPrimary(...array_intersect_key($primary, array_flip($parameters)));

	return $presenter;
}

test('Signal `completed` without the files count', static function (): void {
	$dispatcher = new EventDispatcher();
	$events = [];
	$dispatcher->addListener(UploadCompletedEvent::NAME, static function (UploadCompletedEvent $event) use (&$events): void {
		$events[] = $event;
	});

	createControl($dispatcher)->handleCompleted(NULL);
	createControl($dispatcher)->handleCompleted(2);

	Assert::count(2, $events);
	Assert::same(0, $events[0]->getFilesCount());
	Assert::same(2, $events[1]->getFilesCount());
});

test('Upload of a file with an unsupported type and extension', static function (): void {
	$file = tempnam(TEMP_PATH, 'upload');
	file_put_contents($file, "\0");

	$dispatcher = new EventDispatcher();
	$errors = [];
	$dispatcher->addListener(UploadErrorEvent::NAME, static function (UploadErrorEvent $event) use (&$errors): void {
		$errors[] = $event->getException();
	});

	$upload = new FileUpload(['name' => 'document.unknown', 'size' => 1, 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK]);
	$control = createControl($dispatcher, ['file' => $upload]);
	$control->setAccepted(['image/png', '.pdf']);
	$control->handleUpload();

	Assert::count(1, $errors);
	Assert::type(UploadException::class, $errors[0]);
	Assert::same(UploadException::UNSUPPORTED_TYPE, $errors[0]->getCode());
});

test('Signal `upload` accepts POST requests only', static function (): void {
	Assert::exception(
		static fn () => createControl(new EventDispatcher(), [], 'GET')->handleUpload(),
		BadRequestException::class,
		'The upload signal accepts POST requests only.',
		405
	);
});

test('Secured signals require the token of their link', static function (): void {
	$presenter = createPresenter();

	$control = createControl(new EventDispatcher());
	$presenter->addComponent($control, 'dropZone');

	$createToken = static fn (DropZoneControl $control, string $signal): string => (fn (): string => $this->createSignalToken($signal))->call($control);
	$receive = static function (DropZoneControl $control, string $signal, ?string $token): void {
		$control->loadState(NULL === $token ? [] : ['_sec' => $token]);
		$control->signalReceived($signal);
	};

	Assert::exception(static fn () => $receive($control, 'completed', NULL), BadSignalException::class, 'Invalid security token for the signal "completed" of %a%');
	Assert::exception(static fn () => $receive($control, 'completed', 'invalid'), BadSignalException::class);
	# a token of another signal
	Assert::exception(static fn () => $receive($control, 'completed', $createToken($control, 'upload')), BadSignalException::class);
	Assert::noError(static fn () => $receive($control, 'completed', $createToken($control, 'completed')));
	# PHP resolves the handler case-insensitively, the signal `Completed` reaches handleCompleted() too
	Assert::exception(static fn () => $receive($control, 'Completed', NULL), BadSignalException::class);
	Assert::noError(static fn () => $receive($control, 'COMPLETED', $createToken($control, 'completed')));

	# the token is stable within the session and depends on the component
	Assert::same($createToken($control, 'upload'), $createToken($control, 'upload'));
	$other = createControl(new EventDispatcher());
	$presenter->addComponent($other, 'otherDropZone');
	Assert::notSame($createToken($control, 'upload'), $createToken($other, 'upload'));
});

test('Own signals are recognized in all forms of a destination', static function (): void {
	$control = createControl(new EventDispatcher());
	$resolve = static fn (string $destination): ?string => (fn (): ?string => $this->resolveOwnSignal($destination))->call($control);

	Assert::same('completed', $resolve('completed!'));
	Assert::same('completed', $resolve('completed'));
	Assert::same('completed', $resolve('//completed!'));
	Assert::same('completed', $resolve('completed!?filesCount=2'));
	Assert::same('completed', $resolve('completed!#top'));
	Assert::null($resolve('child:completed!'));
	Assert::null($resolve('child-completed!'));
	Assert::null($resolve('Presenter:action'));
});

test('The token is added to the arguments of links to secured signals', static function (): void {
	$presenter = createPresenter();

	$control = createControl(new EventDispatcher());
	$presenter->addComponent($control, 'dropZone');

	$add = static fn (string $destination, array $args = []): array => (fn (): array => $this->addSignalToken($destination, $args))->call($control);
	$token = (fn (): string => $this->createSignalToken('completed'))->call($control);

	Assert::same(['completed!', ['filesCount' => 2, '_sec' => $token]], $add('completed!', ['filesCount' => 2]));
	# the query replaces the arguments in Nette, it is moved into them with the token
	Assert::same(['completed!', ['filesCount' => '2', '_sec' => $token]], $add('completed!?filesCount=2'));
	Assert::same(['//completed!#top', ['filesCount' => '2', '_sec' => $token]], $add('//completed!?filesCount=2#top'));
	# not secured and not own signals are kept as they are
	Assert::same(['render!?a=1', ['b' => 2]], $add('render!?a=1', ['b' => 2]));
	Assert::same(['child:completed!', []], $add('child:completed!'));
});

/**
 * Uploads the files (name => content) to a drop zone with the accepted files, returns the names of the accepted uploads.
 *
 * @param array<string, string> $files
 * @param string[]              $accepted
 *
 * @return string[]
 */
function acceptedUploads(array $files, array $accepted, bool $strictExtensions = FALSE): array
{
	$acceptedNames = [];

	foreach ($files as $name => $content) {
		$file = tempnam(TEMP_PATH, 'upload');
		file_put_contents($file, $content);

		$dispatcher = new EventDispatcher();
		$dispatcher->addListener(FileUploadEvent::NAME, static function (FileUploadEvent $event) use (&$acceptedNames): void {
			$acceptedNames[] = $event->getFileUpload()->getUntrustedName();
		});

		$upload = new FileUpload(['name' => $name, 'size' => strlen($content), 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK]);
		$control = createControl($dispatcher, ['file' => $upload]);
		$control->setAccepted($accepted);
		$control->setStrictExtensions($strictExtensions);
		$control->handleUpload();
	}

	return $acceptedNames;
}

const PDF = "%PDF-1.4\n%%EOF\n";
const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\x9cc\xf8\x0f\0\0\x01\x01\0\x05\x18\xd8N\0\0\0\0IEND\xaeB`\x82";

test('MIME types with dots and spaces around the items are accepted files', static function (): void {
	$control = createControl(new EventDispatcher());
	$control->addSetting('acceptedFiles', 'application/pdf, application/vnd.openxmlformats-officedocument.wordprocessingml.document ,.docx');

	Assert::same(
		['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
		(fn (): array => $this->acceptedMimeTypes)->call($control),
	);
	Assert::same(['.docx'], (fn (): array => $this->acceptedExtensions)->call($control));
});

test('Extensions are compared case-insensitively', static function (): void {
	Assert::same(['IMG_0001.PDF', 'scan.Pdf'], acceptedUploads(['IMG_0001.PDF' => "\0", 'scan.Pdf' => "\0", 'x.html' => "\0"], ['.pdf']));
	Assert::same(['photo.png'], acceptedUploads(['photo.png' => "\0"], ['.PNG']));
});

test('MIME types with a wildcard accept the detected type', static function (): void {
	Assert::same(['photo.png'], acceptedUploads(['photo.png' => PNG, 'document.pdf' => PDF], ['image/*']));
	Assert::same(['photo.png', 'document.pdf'], acceptedUploads(['photo.png' => PNG, 'document.pdf' => PDF], ['*/*']));
	Assert::same(['document.pdf'], acceptedUploads(['document.pdf' => PDF], ['APPLICATION/PDF']));
});

test('A polyglot file passes by the detected MIME type, the strict mode accepts the extension only', static function (): void {
	$files = ['document.pdf' => PDF, 'poly.html' => PDF . '<script>alert(1)</script>', 'scan.PDF' => PDF];

	Assert::same(['document.pdf', 'poly.html', 'scan.PDF'], acceptedUploads($files, ['application/pdf', '.pdf']));
	Assert::same(['document.pdf', 'scan.PDF'], acceptedUploads($files, ['application/pdf', '.pdf'], TRUE));
	# without accepted files every upload is accepted, also in the strict mode
	Assert::same(['document.pdf', 'poly.html', 'scan.PDF'], acceptedUploads($files, [], TRUE));
});

test('The strict mode without accepted extensions is a misconfiguration', static function (): void {
	Assert::exception(
		static fn () => acceptedUploads(['document.pdf' => PDF], ['application/pdf'], TRUE),
		LogicException::class,
		'The strict mode accepts uploads by their extensions%a%',
	);
});
