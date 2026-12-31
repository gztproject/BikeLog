<?php

namespace App\DataFixtures;

use Doctrine\Persistence\ObjectManager;
use App\Entity\User\User;
use Doctrine\ORM\EntityNotFoundException;
use App\Entity\User\CreateUserCommand;
use Psr\Log\LoggerInterface;
use Exception;
use Doctrine\ORM\Mapping\Driver\DatabaseDriver;
use App\Entity\Model\CreateModelCommand;
use App\Entity\Model\Model;
use App\Entity\Manufacturer\Manufacturer;
use App\Catalogue\CatalogueImporter;
use App\Catalogue\StandardCatalogue;
use App\Entity\ServicePlan\PlanLineCommand;

class ModelsInitializer implements IEntityInitializer {
	/**
	 * Which standard catalogue task each interval column of the file stands for.
	 * The value in the column is the distance in km between two services.
	 */
	private const INTERVAL_COLUMNS = [
			'interval_replace_engineOil' => 'replace_engine_oil',
			'interval_replace_engineOilFilter' => 'replace_engine_oil_filter',
			'interval_replace_sparkPlug' => 'replace_spark_plug',
			'interval_replace_airFilter' => 'replace_air_filter',
			'interval_replace_coolant' => 'replace_coolant',
			'interval_replace_brakeFluid' => 'replace_brake_fluid',
			'interval_replace_secondaryDriveOil' => 'replace_secondary_drive_oil',
			'interval_lubricate_cableBowdens' => 'lubricate_cable_bowdens',
			'interval_checkTension_belt' => 'check_belt_tension',
			'interval_checkTension_chain' => 'check_chain_tension',
			'interval_lubricate_chain' => 'lubricate_chain',
			'interval_repack_steeringStem' => 'repack_steering_stem',
			'interval_checkClearance_valve' => 'check_valve_clearance',
			'interval_replace_ClutchFluid' => 'replace_clutch_fluid'
	];

	private $manager;
	private $path;
	private $picturePath;
	private $logger;
	private $mfgs;

	/**
	 * Models initializer
	 *
	 * @param string $path
	 *        	Relative path to .tsv file
	 * @param ObjectManager $manager
	 *        	DB manager to use for storing entities
	 */
	public function __construct(ObjectManager $manager, string $path, string $picture_path, array $mfgs, LoggerInterface $loggerInterface) {
		$this->manager = $manager;
		$devpath = __DIR__ . str_replace(".tsv", "-dev.tsv", $path);
		$this->path = file_exists($devpath)?$devpath:__DIR__ . $path;
		$this->picturePath = __DIR__ . $picture_path;
		$this->logger = $loggerInterface;
		$this->mfgs = $mfgs;
	}

	/**
	 *
	 * @return array Array of generated bike models
	 */
	public function generate(User $migrator): array {
		$fileReader = new ImportFileReader ( $this->logger );
		$rows = $fileReader->GetRows ( $this->path );

		// The catalogue is one list for everybody: every model's plan points at
		// the same task for "replace engine oil".
		$importer = new CatalogueImporter ( $this->manager, new StandardCatalogue () );
		// A new install starts with the whole standard catalogue, not only the
		// tasks the models of the file happen to use.
		$importer->import ( $migrator );
		$tasks = $importer->ensureTasks ( array_values ( self::INTERVAL_COLUMNS ), $migrator );

		$models = array ();
		foreach ( $rows as $row ) {

			$mfg = $this->getManufacturer ( $row ["manufacturer"] );
			if ($mfg == null)
				throw new EntityNotFoundException ( 'Manufacturer ' . $row ["manufacturer"] . ' doesn\'t exist.' );

			$cmc = new CreateModelCommand ();

			$cmc->name = $row ["name"];
			$cmc->alterName = $row ["alterName"];
			$cmc->displacement = $row ["displacement"];
			$cmc->vinRanges = explode ( ",", $row ["vinRanges"] );
			$cmc->yearFrom = $row ["yearFrom"];
			$cmc->yearTo = $row ["yearTo"];
			$this->logger->debug ( $row ["fuelTankSize"] );
			$cmc->fuelTankSize = ( float ) str_replace ( ",", ".", $row ["fuelTankSize"] );

			if ($row ["imageFile"]) {
				$path = $this->picturePath . $row ["imageFile"];
				$originalFilename = pathinfo ( $path, PATHINFO_FILENAME );
				// this is needed to safely include the file name as part of the URL
				$safeFilename = transliterator_transliterate ( 'Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()', $originalFilename );
				$newFilename = $safeFilename . '-' . uniqid () . '.' . pathinfo ( $path, PATHINFO_EXTENSION );

				// Move the file to the directory where brochures are stored

				$newPath = realpath ( __DIR__ . "/../../public/uploads/models" ) . "/" . $newFilename;
				$this->logger->debug ( "Moving " . $path . " to " . $newPath );
				copy ( $path, $newPath );

				$cmc->pictureFilename = $newFilename;
			}

			$model = $mfg->createModel ( $cmc, $migrator );
			echo("Created model ". $model . "\n");
			foreach ( $row as $column => $interval ) {
				if (strpos ( $column, "interval_" ) !== 0)
					continue;
				if (! array_key_exists ( $column, self::INTERVAL_COLUMNS ))
					throw new Exception ( 'Column ' . $column . ' is not a known service task. Add it to ModelsInitializer::INTERVAL_COLUMNS.' );
				if (trim ( $interval ) == "" || $interval == 0)
					continue;

				$command = new PlanLineCommand ();
				$command->task = $tasks [self::INTERVAL_COLUMNS [$column]];
				$command->distance = ( int ) $interval;
				$this->logger->debug ( "Plan line: " . $command->task->getName () . " every " . $interval . " km." );
				$this->manager->persist ( $model->createPlanLine ( $command, $migrator ) );
			}

			$this->manager->persist ( $model );
			$this->manager->persist ( $mfg );
			array_push ( $models, $model );
			$this->manager->flush ();
		}
		return $models;
	}

	/**
	 *
	 * @param string $name
	 * @return Manufacturer
	 */
	private function getManufacturer(string $name): Manufacturer {
		foreach ( $this->mfgs as $mfg ) {
			if ($mfg->getName () === $name) {
				return $mfg;
			}
		}
		return null;
	}
}
