<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\View;

use App\Application\Regulation\View\DatexVehicleConditionView;
use App\Domain\Regulation\Enum\CritairEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatexVehicleConditionViewTest extends TestCase
{
    public function testPedestrians(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::PEDESTRIANS->value, isExempted: true);

        $this->assertSame(VehicleTypeEnum::PEDESTRIANS->value, $view->nonVehicularRoadUser);
        $this->assertNull($view->type);
        $this->assertNull($view->vehicleUsage);
        $this->assertFalse($view->isOther);
        $this->assertTrue($view->isExempted);
    }

    public function testEmergencyServices(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::EMERGENCY_SERVICES->value, isExempted: true);

        $this->assertSame(VehicleTypeEnum::EMERGENCY_SERVICES->value, $view->vehicleUsage);
        $this->assertNull($view->type);
    }

    public function testRoadMaintenanceOrConstruction(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::ROAD_MAINTENANCE_OR_CONSTRUCTION->value, isExempted: true);

        $this->assertSame('roadMaintenanceOrConstruction', $view->vehicleUsage);
        $this->assertNull($view->type);
        $this->assertFalse($view->isOther);
    }

    public function testPoliceCollapsesToEmergencyServicesInDatex(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::POLICE->value, isExempted: true);

        $this->assertSame('emergencyServices', $view->vehicleUsage);
        $this->assertNull($view->type);
        $this->assertFalse($view->isOther);
    }

    public function testCommercialMapsToBusVehicleType(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::COMMERCIAL->value, isExempted: true);

        $this->assertSame('bus', $view->type);
        $this->assertNull($view->vehicleUsage);
        $this->assertFalse($view->isOther);
    }

    #[DataProvider('provideVehicleUsages')]
    public function testVehicleUsages(string $vehicleType): void
    {
        $view = new DatexVehicleConditionView($vehicleType, isExempted: true);

        $this->assertSame($vehicleType, $view->vehicleUsage);
        $this->assertNull($view->type);
        $this->assertFalse($view->isOther);
    }

    public static function provideVehicleUsages(): array
    {
        return [
            [VehicleTypeEnum::TAXI->value],
            [VehicleTypeEnum::CAR_SHARING->value],
            [VehicleTypeEnum::CITY_LOGISTICS->value],
        ];
    }

    public function testDesserteLocaleMapsToAccessConditionDestinationTraffic(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::DESSERTE_LOCALE->value, isExempted: true);

        $this->assertSame('destinationTraffic', $view->accessConditionType);
        $this->assertNull($view->type);
        $this->assertNull($view->vehicleUsage);
        $this->assertNull($view->nonVehicularRoadUser);
        $this->assertFalse($view->isOther);
        $this->assertTrue($view->isExempted);
    }

    public function testLocalResidentMapsToDriverCharacteristic(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::LOCAL_RESIDENT->value, isExempted: true);

        $this->assertSame('localResident', $view->driverCharacteristic);
        $this->assertNull($view->type);
        $this->assertNull($view->vehicleUsage);
        $this->assertNull($view->nonVehicularRoadUser);
        $this->assertNull($view->accessConditionType);
        $this->assertFalse($view->isOther);
        $this->assertTrue($view->isExempted);
    }

    public function testZfeVehicleCategories(): void
    {
        // Leurs valeurs sont celles du VehicleTypeEnum de DATEX II : elles sont exposées telles quelles
        foreach ([
            VehicleTypeEnum::PASSENGER_CAR,
            VehicleTypeEnum::LIGHT_COMMERCIAL_VEHICLE,
            VehicleTypeEnum::BUS,
            VehicleTypeEnum::MOTORCYCLE,
        ] as $category) {
            $view = new DatexVehicleConditionView($category->value);

            $this->assertSame($category->value, $view->type);
            $this->assertNull($view->vehicleUsage);
            $this->assertFalse($view->isOther);
        }
    }

    public function testZfeExemptions(): void
    {
        $military = new DatexVehicleConditionView(VehicleTypeEnum::MILITARY->value, isExempted: true);
        $this->assertSame('military', $military->vehicleUsage);
        $this->assertNull($military->type);

        $disabled = new DatexVehicleConditionView(VehicleTypeEnum::DISABLED_WITH_PERMIT->value, isExempted: true);
        $this->assertSame('disabledWithPermit', $disabled->driverCharacteristic);
        $this->assertNull($disabled->type);

        // Sans équivalent DATEX II : exposés en texte libre, comme le type « Autres »
        $publicTransport = new DatexVehicleConditionView(VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT->value, isExempted: true);
        $this->assertTrue($publicTransport->isOther);
        $this->assertSame('Transports en commun à faibles émissions', $publicTransport->otherTypeText);
        $this->assertNull($publicTransport->type);

        $zfePass = new DatexVehicleConditionView(VehicleTypeEnum::ZFE_PASS->value, isExempted: true);
        $this->assertTrue($zfePass->isOther);
        $this->assertSame('Pass ZFE', $zfePass->otherTypeText);
    }

    public function testCritair(): void
    {
        $view = new DatexVehicleConditionView(CritairEnum::CRITAIR_3->value);

        $this->assertSame(CritairEnum::CRITAIR_3->value, $view->emissionClassificationOther);
    }

    public function testOther(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::OTHER->value, otherTypeText: 'Trottinettes');

        $this->assertTrue($view->isOther);
        $this->assertSame('Trottinettes', $view->otherTypeText);
        $this->assertNull($view->type);
    }

    public function testHazardousMaterials(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::HAZARDOUS_MATERIALS->value);

        $this->assertTrue($view->isDangerousSubstances);
        $this->assertNull($view->type);
    }

    public function testDefaultFallsThroughToType(): void
    {
        $view = new DatexVehicleConditionView(VehicleTypeEnum::HEAVY_GOODS_VEHICLE->value, maxWeight: 3.5);

        $this->assertSame('heavyGoodsVehicle', $view->type);
        $this->assertSame(3.5, $view->maxWeight);
    }
}
