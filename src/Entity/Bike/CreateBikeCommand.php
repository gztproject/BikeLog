<?php

namespace App\Entity\Bike;

class CreateBikeCommand
{
	public $owner;
	public $model;
	/** One of the Bike::KIND_ constants. */
	public $kind = Bike::KIND_MOTORCYCLE;
	public $nickname;
	public $purchasePrice;
	public $purchaseOdometer;
	public $purchaseDate;
	public $year;
	public $vin;
	public $pictureFilename;
	public $fuelTanksize;
	/** One of the keys of VehicleColour::NAMES; without one the vehicle gets the next that is free. */
	public $colour;
	
	
	public function __get($name) {
		return $this->$name;
	}
	
	public function __set($name, $value) {
		$this->$name = $value;
	}	
}
