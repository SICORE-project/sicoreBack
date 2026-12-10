<?php

namespace Tests\Unit;

use App\Support\TeacherRib;
use PHPUnit\Framework\TestCase;

class TeacherRibTest extends TestCase
{
    public function test_excel_examples_and_invalid_lengths(): void
    {
        foreach ([
            ['SN012', '01301', '035159896701', '97'],
            ['SN010', '01520', '015618200086', '22'],
            ['SN012', '08276', '027635000077', '47'],
            ['SN010', '11415', '020073700011', '90'],
            ['SN010', '01520', '020646600041', '82'],
            ['SN012', '05290', '035196158401', '55'],
        ] as [$bank, $branch, $account, $key]) {
            self::assertSame($key, TeacherRib::key($bank, $branch, $account));
        }
        self::assertSame('07', TeacherRib::key('SN012', '01301', '000000000017'));
        self::assertNull(TeacherRib::key('SN012', '013010', '035159896701'));
        self::assertNull(TeacherRib::key('SN012', '01301', '0351598967010'));
        self::assertNull(TeacherRib::key('SN012', '01301', '03515989670A'));
    }

    public function test_entered_key_is_kept_and_missing_key_is_calculated(): void
    {
        // Clé saisie : conservée telle quelle (le contrôle est fait par keyRule).
        $account = TeacherRib::prepare([
            'code_banque' => 'sn012', 'code_guichet' => '01301',
            'numero_compte' => '035159896701', 'cle_rib' => ' 97 ', 'rib' => 'incorrect',
        ]);
        self::assertSame('97', $account['cle_rib']);
        self::assertSame('SN0120130103515989670197', $account['rib']);
        self::assertSame(24, strlen($account['rib']));
        self::assertNull(TeacherRib::mismatch($account));

        // Clé absente (import CSV sans colonne clé) : clé calculée.
        $account = TeacherRib::prepare(['code_banque' => 'SN012', 'code_guichet' => '01301', 'numero_compte' => '035159896701']);
        self::assertSame('97', $account['cle_rib']);
    }

    public function test_wrong_key_branch_or_account_is_reported(): void
    {
        $account = TeacherRib::prepare([
            'code_banque' => 'SN012', 'code_guichet' => '01301', 'numero_compte' => '035159896701', 'cle_rib' => '12',
        ]);
        self::assertSame('12', $account['cle_rib']);
        self::assertSame('97', TeacherRib::mismatch($account));

        $rules = [
            'cle_rib' => [TeacherRib::keyRule($account)],
            'code_guichet' => [TeacherRib::keyRule($account, 'code_guichet')],
            'numero_compte' => [TeacherRib::keyRule($account, 'numero_compte')],
        ];
        $errors = $this->validator($account, $rules)->errors();
        self::assertStringContainsString('saisie (12)', $errors->first('cle_rib'));
        self::assertStringContainsString('calculée par le système (97)', $errors->first('cle_rib'));
        self::assertStringContainsString('Code guichet à vérifier', $errors->first('code_guichet'));
        self::assertStringContainsString('Numéro de compte à vérifier', $errors->first('numero_compte'));

        // Erreur de frappe dans le code guichet : la clé juste ne correspond plus.
        $typo = TeacherRib::prepare(['code_banque' => 'SN012', 'code_guichet' => '01310', 'numero_compte' => '035159896701', 'cle_rib' => '97']);
        self::assertNotNull(TeacherRib::mismatch($typo));

        // RIB cohérent : aucune erreur.
        $ok = TeacherRib::prepare(['code_banque' => 'SN012', 'code_guichet' => '01301', 'numero_compte' => '035159896701', 'cle_rib' => '97']);
        self::assertFalse($this->validator($ok, ['cle_rib' => [TeacherRib::keyRule($ok)]])->fails());
    }

    private function validator(array $data, array $rules): \Illuminate\Validation\Validator
    {
        $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'fr');

        return new \Illuminate\Validation\Validator($translator, $data, $rules);
    }
}
