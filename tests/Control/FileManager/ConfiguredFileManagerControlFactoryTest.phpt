<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Tests\Control\FileManager;

use Tester\Assert;
use ReflectionMethod;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
use SixtyEightPublishers\FileBundle\Tests\ContainerFactory;
use SixtyEightPublishers\FileBundle\Entity\Basic\File as BasicFile;
use SixtyEightPublishers\FileBundle\Event\DropZoneControlSetupEvent;
use SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl;
use SixtyEightPublishers\FileBundle\Control\FileManager\FileManagerControl;
use SixtyEightPublishers\FileBundle\Control\FileManager\ConfiguredFileManagerControlFactory;

require __DIR__ . '/../../bootstrap.php';

function resolveTemplate(FileManagerControl $control): string
{
	return (new ReflectionMethod($control, 'getTemplateFileResolver'))->invoke($control)->resolve();
}

test('Templates prefixed with `@` are relative to the directory with default templates', static function (): void {
	$factory = ContainerFactory::create([
		'entity' => BasicFile::class,
		'file_managers' => [
			'relative' => [
				'template' => '@fileManagerControl.latte',
			],
			'relative_escaped' => [ # nette/di 3.2+ escapes quoted strings in NEON files this way
				'template' => '@@fileManagerControl.latte',
			],
			'absolute' => [
				'template' => __DIR__ . '/../../../src/Control/FileManager/templates/fileManagerControl.latte',
			],
		],
	])->getByType(ConfiguredFileManagerControlFactory::class);

	$expected = realpath(__DIR__ . '/../../../src/Control/FileManager/templates/fileManagerControl.latte');

	Assert::same($expected, resolveTemplate($factory->create($factory->createArgs('relative'))));
	Assert::same($expected, resolveTemplate($factory->create($factory->createArgs('relative_escaped'))));
	Assert::same($expected, resolveTemplate($factory->create($factory->createArgs('absolute'))));
});

test('The drop zone gets the strict mode of extensions from the configuration', static function (): void {
	$factory = ContainerFactory::create([
		'entity' => BasicFile::class,
		'file_managers' => [
			'default' => [],
			'strict' => [
				'dropzone' => [
					'strict_extensions' => TRUE,
				],
			],
		],
	])->getByType(ConfiguredFileManagerControlFactory::class);

	$isStrict = static function (string $name) use ($factory): bool {
		$dropZone = new DropZoneControl(new Request(new UrlScript('http://localhost/')), new Response());
		$factory->create($factory->createArgs($name))->getEventDispatcher()->dispatch(new DropZoneControlSetupEvent($dropZone), DropZoneControlSetupEvent::NAME);

		return (fn (): bool => $this->strictExtensions)->call($dropZone);
	};

	Assert::false($isStrict('default'));
	Assert::true($isStrict('strict'));
});
