<?php

declare(strict_types=1);

namespace App\Infrastructure\Validator;

use Doctrine\DBAL\Connection;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class ValidGeoJsonGeometryConstraintValidator extends ConstraintValidator
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidGeoJsonGeometryConstraint) {
            throw new UnexpectedValueException($constraint, ValidGeoJsonGeometryConstraint::class);
        }

        // Transaction imbriquée (savepoint) : une erreur SQL ne doit pas interrompre la transaction englobante,
        // sinon toutes les requêtes suivantes échouent (ex. autres tracés d'un même arrêté envoyé via l'API).
        $this->connection->beginTransaction();

        try {
            $this->connection->fetchAssociative(
                'SELECT ST_GeomFromGeoJSON(:value)',
                ['value' => $value],
            );
        } catch (\Exception $e) {
            $this->connection->rollBack();
            $this->context->buildViolation('geojson.error.invalid_geometry')
                ->addViolation();

            return;
        }

        $this->connection->commit();

        if ($value === null || $value === '' || !$constraint->types) {
            return;
        }

        $type = json_decode($value, true)['type'] ?? null;

        if (!\in_array($type, $constraint->types, true)) {
            $this->context->buildViolation($constraint->typeMessage)
                ->setParameter('{{ types }}', implode(', ', $constraint->types))
                ->addViolation();
        }
    }
}
