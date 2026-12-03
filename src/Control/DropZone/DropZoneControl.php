<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Control\DropZone;

use LogicException;
use Nette\Utils\Json;
use Nette\Http\IRequest;
use Nette\HtmlStringable;
use Nette\Http\IResponse;
use Nette\Http\FileUpload;
use Nette\Application\UI\Control;
use Nette\Application\BadRequestException;
use SixtyEightPublishers\FileBundle\Event\FileUploadEvent;
use SixtyEightPublishers\FileBundle\Event\UploadErrorEvent;
use SixtyEightPublishers\FileBundle\Exception\UploadException;
use SixtyEightPublishers\FileBundle\Event\UploadCompletedEvent;
use SixtyEightPublishers\FileBundle\Control\SecuredSignalsTrait;
use SixtyEightPublishers\TranslationBridge\TranslatorAwareTrait;
use SixtyEightPublishers\FileBundle\Exception\ExceptionInterface;
use SixtyEightPublishers\TranslationBridge\TranslatorAwareInterface;
use SixtyEightPublishers\FileBundle\Exception\InvalidArgumentException;
use SixtyEightPublishers\EventDispatcherExtra\EventDispatcherAwareTrait;
use SixtyEightPublishers\EventDispatcherExtra\EventDispatcherAwareInterface;
use SixtyEightPublishers\SmartNetteComponent\Bridge\Nette\Application\TemplateResolverTrait;

final class DropZoneControl extends Control implements TranslatorAwareInterface, EventDispatcherAwareInterface
{
	use TranslatorAwareTrait;
	use EventDispatcherAwareTrait;
	use TemplateResolverTrait;
	use SecuredSignalsTrait;

	/** @var \Nette\Http\IRequest  */
	private $request;

	/** @var \Nette\Http\IResponse  */
	private $response;

	/** @var array  */
	private $settings = [];

	/** @var string[]  */
	private $acceptedMimeTypes = [];

	/** @var string[]  */
	private $acceptedExtensions = [];

	/** @var bool */
	private $strictExtensions = FALSE;

	/** @var NULL|string */
	private $dropZoneId;

	/** @var \Nette\HtmlStringable[] */
	private $contentHtml = [];

	/** @var array */
	private $extensions = [];

	/**
	 * @param \Nette\Http\IRequest  $request
	 * @param \Nette\Http\IResponse $response
	 */
	public function __construct(IRequest $request, IResponse $response)
	{
		$this->request = $request;
		$this->response = $response;
	}

	/**
	 * @internal
	 *
	 * @return void
	 */
	public function handleUpload(): void
	{
		# the uploaded file comes in a POST request (Dropzone), a GET request has no file
		if (!$this->request->isMethod('POST')) {
			throw new BadRequestException('The upload signal accepts POST requests only.', 405);
		}

		try {
			$file = $this->request->getFile('file');

			if (!$file instanceof FileUpload || !$file->isOk()) {
				throw UploadException::invalidFileUpload();
			}

			if (!$this->isUploadAcceptable($file)) {
				throw UploadException::unsupportedType($file->getContentType() ?? $file->getUntrustedName());
			}

			$this->eventDispatcher->dispatch(new FileUploadEvent($file), FileUploadEvent::NAME);
		} catch (ExceptionInterface $e) {
			$this->eventDispatcher->dispatch(new UploadErrorEvent($e), UploadErrorEvent::NAME);
			$this->response->setCode(IResponse::S406_NOT_ACCEPTABLE);
		}
	}

	/**
	 * @internal
	 *
	 * @param int|NULL $filesCount
	 *
	 * @return void
	 */
	public function handleCompleted(?int $filesCount = NULL): void
	{
		$this->eventDispatcher->dispatch(new UploadCompletedEvent($filesCount ?? 0), UploadCompletedEvent::NAME);
	}

	/**
	 * {@inheritdoc}
	 */
	protected function getSecuredSignals(): array
	{
		return ['upload', 'completed'];
	}

	/**
	 * @internal
	 *
	 * @return void
	 * @throws \Nette\Application\UI\InvalidLinkException
	 * @throws \Nette\Utils\JsonException
	 */
	public function render(): void
	{
		$this->template->setTranslator($this->getPrefixedTranslator());

		$this->template->settings = Json::encode(array_merge([
			'url' => $this->link('upload!'),
		], $this->settings));

		$this->template->extensions = Json::encode(array_merge($this->getDefaultExtensions(), $this->extensions));
		$this->template->contentHtml = $this->contentHtml;
		$this->template->dropzoneId = $this->dropZoneId ?? ($this->getUniqueId() . '--dropzone');

		$this->doRender();
	}

	/**
	 * @param \Nette\HtmlStringable $htmlString
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function addContentHtml(HtmlStringable $htmlString): self
	{
		if ($htmlString instanceof Content\TranslatableHtmlStringInterface) {
			$htmlString->setTranslator($this->getPrefixedTranslator());
		}

		if ($htmlString instanceof Content\ProgressBar) {
			$this->addExtension('progressbar');
		}

		$this->contentHtml[] = $htmlString;

		return $this;
	}

	/**
	 * @param array $settings
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function setSettings(array $settings): self
	{
		foreach ($settings as $key => $setting) {
			$this->addSetting($key, $setting);
		}

		return $this;
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function addSetting(string $key, $value): self
	{
		if ($key === 'acceptedFiles') {
			$this->setAccepted(is_array($value) ? $value : explode(',', (string) $value));
		} else {
			$this->settings[$key] = $value;
		}

		return $this;
	}

	/**
	 * @param array $accepted
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function setAccepted(array $accepted): self
	{
		$this->acceptedExtensions = $this->acceptedMimeTypes = [];

		foreach ($accepted as $accept) {
			# Dropzone trims the items of `acceptedFiles` too
			$accept = trim((string) $accept);

			# MIME types like application/vnd.openxmlformats-officedocument.wordprocessingml.document contain dots
			if (preg_match('~^[-\w.+*]+/[-\w.+*]+$~', $accept)) {
				$this->acceptedMimeTypes[] = $accept;
			} elseif (preg_match('~^\.[\w\.]+$~', $accept)) {
				$this->acceptedExtensions[] = $accept;
			} else {
				throw new InvalidArgumentException(sprintf(
					'Accepted file type "%s" is not valid mime-type or file extension.',
					$accept
				));
			}
		}

		$this->settings['acceptedFiles'] = implode(',', $accepted);

		return $this;
	}

	/**
	 * In the strict mode, the server accepts an upload by the extension of its name only, the accepted MIME types
	 * are used by Dropzone in the browser. The file is saved with the extension of its name and a web server usually
	 * serves it by the extension: a polyglot file (e.g. `%PDF…<script>` detected as `application/pdf`) named `x.html`
	 * passes the accepted MIME type `application/pdf`, but not the strict mode with the accepted extension `.pdf`.
	 *
	 * @param bool $strictExtensions
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function setStrictExtensions(bool $strictExtensions): self
	{
		$this->strictExtensions = $strictExtensions;

		return $this;
	}

	/**
	 * @param string $dropZoneId
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function setDropZoneId(string $dropZoneId): self
	{
		$this->dropZoneId = $dropZoneId;

		return $this;
	}

	/**
	 * @param string $name
	 * @param array  $options
	 *
	 * @return \SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl
	 */
	public function addExtension(string $name, array $options = []): self
	{
		$this->extensions[$name] = $options;

		return $this;
	}

	/**
	 * @param \Nette\Http\FileUpload $upload
	 *
	 * @return bool
	 */
	private function isUploadAcceptable(FileUpload $upload): bool
	{
		if (empty($this->acceptedMimeTypes) && empty($this->acceptedExtensions)) {
			return TRUE;
		}

		if ($this->strictExtensions && empty($this->acceptedExtensions)) {
			# a misconfiguration, not an upload error (ExceptionInterface would be reported as a refused file)
			throw new LogicException('The strict mode accepts uploads by their extensions, add the accepted extensions to the accepted files.');
		}

		# the type detected from the content of the file (finfo), MIME types are case-insensitive
		if (!$this->strictExtensions && is_string($mime = $upload->getContentType())) {
			$mime = strtolower($mime);
			$acceptedForms = [ $mime, strtok($mime, '/') . '/*', '*/*' ];

			foreach ($this->acceptedMimeTypes as $acceptedMimeType) {
				if (in_array(strtolower($acceptedMimeType), $acceptedForms, TRUE)) {
					return TRUE;
				}
			}
		}

		# case-insensitive like Dropzone, e.g. IMG_0001.JPG and `.jpg`
		$name = strtolower($upload->getUntrustedName());

		foreach ($this->acceptedExtensions as $acceptedExtension) {
			if (str_ends_with($name, strtolower($acceptedExtension))) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * @return array
	 * @throws \Nette\Application\UI\InvalidLinkException
	 */
	private function getDefaultExtensions(): array
	{
		return [
			'completed_signal' => [
				'count_parameter' => $this->getUniqueId() . '-filesCount',
				'url' => $this->link('completed!'),
			],
		];
	}
}
