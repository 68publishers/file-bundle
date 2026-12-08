<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Tests\Control\FileManager;

use Tester\Assert;
use LogicException;
use RuntimeException;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Nette\Http\FileUpload;
use Doctrine\ORM\EntityManager;
use Doctrine\DBAL\DriverManager;
use SixtyEightPublishers\FileStorage\FileInfo;
use SixtyEightPublishers\FileStorage\PathInfo;
use SixtyEightPublishers\FileStorage\Config\Config;
use SixtyEightPublishers\FileBundle\Entity\Basic\File;
use SixtyEightPublishers\FileBundle\Entity\FileInterface;
use SixtyEightPublishers\FileBundle\Storage\ArrayDataStorage;
use SixtyEightPublishers\DoctrinePersistence\TransactionFactory;
use SixtyEightPublishers\DoctrinePersistence\TransactionTracker;
use SixtyEightPublishers\FileStorage\LinkGenerator\LinkGenerator;
use SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControl;
use SixtyEightPublishers\FileBundle\Storage\Options\OptionsInterface;
use SixtyEightPublishers\FileBundle\Exception\FileManipulationException;
use SixtyEightPublishers\DoctrinePersistence\FinallyCallbackQueueInvoker;
use SixtyEightPublishers\FileBundle\Control\FileManager\FileManagerControl;
use SixtyEightPublishers\FileBundle\Storage\Manipulator\AbstractManipulator;
use SixtyEightPublishers\FileBundle\Control\DropZone\DropZoneControlFactoryInterface;
use SixtyEightPublishers\FileBundle\Storage\Manipulator\Save\SaveManipulatorInterface;
use SixtyEightPublishers\FileBundle\Storage\Manipulator\Delete\DeleteManipulatorInterface;

require __DIR__ . '/../../bootstrap.php';

test('An error of the transaction that replaces the oldest file is reported as FileManipulationException', static function (): void {
	# a real transaction over SQLite, the flush fails like a database error
	$em = new EntityManager(
		DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => TRUE]),
		ORMSetup::createAttributeMetadataConfiguration([TEMP_PATH], TRUE)
	);
	$em->getEventManager()->addEventListener(Events::preFlush, new class {
		public function preFlush(): void
		{
			throw new RuntimeException('Flush failed.');
		}
	});

	$file = new File(new FileInfo(new LinkGenerator(new Config([])), new PathInfo('files', 'existing', 'txt'), 'default'));
	$storage = new ArrayDataStorage([$file]);
	$storage->addManipulator(new class extends AbstractManipulator implements DeleteManipulatorInterface {
		public function __invoke(OptionsInterface $options, FileInterface $file): void
		{
		}
	});
	$storage->addManipulator(new class($file) extends AbstractManipulator implements SaveManipulatorInterface {
		public function __construct(private FileInterface $file)
		{
		}

		public function __invoke(OptionsInterface $options, FileUpload $fileUpload): FileInterface
		{
			return $this->file;
		}
	});

	$control = new FileManagerControl($storage, new class implements DropZoneControlFactoryInterface {
		public function create(): DropZoneControl
		{
			throw new LogicException('Not used.');
		}
	}, new TransactionFactory($em, new FinallyCallbackQueueInvoker(), new TransactionTracker()));
	$control->setMaxAllowedFiles(1);
	$control->setDeleteExistingFileIfMaxAllowedReached(TRUE);

	$upload = new FileUpload(['name' => 'new.txt', 'size' => 1, 'tmp_name' => '', 'error' => UPLOAD_ERR_OK]);

	# the drop zone reports ExceptionInterface to the user (406), other errors end as 500
	$e = Assert::exception(
		static fn () => (fn () => $this->uploadFile($upload))->call($control),
		FileManipulationException::class,
		'Error during manipulation upload new and delete existing on file.'
	);
	Assert::type(RuntimeException::class, $e->getPrevious());
	Assert::same('Flush failed.', $e->getPrevious()->getMessage());
});
