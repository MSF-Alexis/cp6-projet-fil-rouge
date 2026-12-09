<?php

declare(strict_types=1);

namespace PretMateriel\Exception;

use RuntimeException;

/**
 * Une regle metier est refusee (materiel inconnu, plus de stock, emprunt deja rendu...).
 * Ce n'est pas une panne : le message peut etre montre a l'utilisateur.
 */
final class BusinessRuleViolation extends RuntimeException
{
}
