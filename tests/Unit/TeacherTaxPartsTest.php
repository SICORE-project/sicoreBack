<?php

namespace Tests\Unit;

use App\Http\Requests\Administration\Personnel\StoreEnseignantRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TeacherTaxPartsTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'célibataire sans enfant' => [true, 0, false, 1.0],
            'célibataire, 3 enfants' => [true, 3, false, 2.5],
            'marié, conjoint sans emploi' => [false, 0, false, 2.0],
            'marié, conjoint qui travaille' => [false, 0, true, 1.5],
            'marié, conjoint qui travaille, 2 enfants' => [false, 2, true, 2.5],
            'plafond de 5 parts' => [false, 10, false, 5.0],
            'plafond de 5 parts, conjoint qui travaille' => [false, 10, true, 5.0],
            'conjoint qui travaille, 7 enfants' => [false, 7, true, 5.0],
            'conjoint qui travaille, 6 enfants' => [false, 6, true, 4.5],
        ];
    }

    #[DataProvider('cases')]
    public function test_tax_parts(bool $celibataire, int $enfants, bool $conjointTravaille, float $attendu): void
    {
        $request = new class extends StoreEnseignantRequest {
            public function parts(bool $c, int $e, bool $t): float { return $this->teacherTaxParts($c, $e, $t); }
        };
        $this->assertSame($attendu, (float) $request->parts($celibataire, $enfants, $conjointTravaille));
    }
}
