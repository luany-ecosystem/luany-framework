<?php

namespace Luany\Framework\Tests;

use Luany\Framework\Support\Translator;
use Luany\Framework\Validation\Validator;
use PHPUnit\Framework\TestCase;

class TranslatedValidationTest extends TestCase
{
    private string $lang;

    protected function setUp(): void
    {
        $this->lang = sys_get_temp_dir() . '/luany-lang-' . bin2hex(random_bytes(4));
        mkdir($this->lang);
    }

    protected function tearDown(): void
    {
        Validator::setTranslator(null);
        exec('rm -rf ' . escapeshellarg($this->lang));
    }

    private function translator(string $locale): Translator
    {
        return new Translator($this->lang, $locale, 'en', ['en', 'pt', 'pt_AO', 'pt_BR']);
    }

    private function useTranslator(Translator $t): void
    {
        Validator::setTranslator(fn (string $key, array $replace): ?string => $t->has($key) ? $t->get($key, $replace) : null);
    }

    public function test_regional_locale_falls_back_to_language_then_fallback(): void
    {
        file_put_contents($this->lang . '/pt.php', "<?php return ['ola' => 'Olá', 'so.pt' => 'só pt'];");
        file_put_contents($this->lang . '/pt_AO.php', "<?php return ['ola' => 'Olá, mano'];");
        file_put_contents($this->lang . '/en.php', "<?php return ['so.en' => 'only en'];");

        $t = $this->translator('pt_AO');
        $this->assertSame(['pt_AO', 'pt', 'en'], $t->chain());
        $this->assertSame('Olá, mano', $t->get('ola'));
        $this->assertSame('só pt', $t->get('so.pt'));
        $this->assertSame('only en', $t->get('so.en'));
        $this->assertSame('nada', $t->get('nada'));
    }

    public function test_validation_messages_follow_the_locale(): void
    {
        file_put_contents($this->lang . '/pt.php', "<?php return [
            'validation.required' => 'O campo :field é obrigatório.',
            'validation.between.numeric' => 'O campo :field tem de estar entre :min e :max.',
            'validation.max.string' => 'O campo :field não pode ter mais de :max caracteres.',
        ];");
        $this->useTranslator($this->translator('pt_AO'));

        $v = Validator::make(['nome' => '', 'idade' => '15', 'bio' => str_repeat('x', 10)], [
            'nome'  => 'required',
            'idade' => 'integer|between:18,99',
            'bio'   => 'string|max:5',
        ]);

        $this->assertSame([
            'nome'  => ['O campo nome é obrigatório.'],
            'idade' => ['O campo idade tem de estar entre 18 e 99.'],
            'bio'   => ['O campo bio não pode ter mais de 5 caracteres.'],
        ], $v->errors());
    }

    public function test_app_files_override_default_tables(): void
    {
        $package = $this->lang . '/package';
        mkdir($package);
        file_put_contents($package . '/pt.php', "<?php return ['validation.required' => 'Falta :field.', 'validation.file' => 'Envie um ficheiro em :field.'];");
        file_put_contents($this->lang . '/pt.php', "<?php return ['validation.required' => 'Preencha :field.'];");
        $this->useTranslator(new Translator($this->lang, 'pt', 'en', ['en', 'pt'], [$package]));

        $this->assertSame(['Preencha nome.'], Validator::make([], ['nome' => 'required'])->errors()['nome']);
        $this->assertSame(['Envie um ficheiro em doc.'], Validator::make(['doc' => 'x'], ['doc' => 'file'])->errors()['doc']);
    }

    public function test_english_without_a_translation(): void
    {
        $this->useTranslator($this->translator('en'));
        $this->assertSame(['The nome field is required.'], Validator::make([], ['nome' => 'required'])->errors()['nome']);

        Validator::setTranslator(null);
        $this->assertSame(['The fim field must be a date after 2030-01-01.'], Validator::make(['fim' => '2020-01-01'], ['fim' => 'after:2030-01-01'])->errors()['fim']);
    }

    public function test_locale_names_cannot_escape_the_lang_directory(): void
    {
        $t = new Translator($this->lang, '../../etc/passwd', 'en', []);
        $this->assertSame('x', $t->get('x'));
    }
}
