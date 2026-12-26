<?php

namespace Omnibridge\Symfony\Tests\Omnibase;

use Base\Field\Type\CurrencyType;
use Base\Field\Type\RouteType;
use Base\Field\Type\SelectType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The list of a select once its form is refused: the one the page printed, the value sent selected under its label.
 * A list a loader gives (the currencies, the routes) was rebuilt from the value alone, "0" in place of "Euro".
 *
 * Needs the core and a host kernel: run in the omnibase harness (see LayoutSettingListTypeTest).
 */
class SelectTypeRefusedTest extends KernelTestCase
{
    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists('Base\\Service\\SettingBag')) {
            self::markTestSkipped('Requires omnisense/omnibase and a host application kernel (the omnibase harness).');
        }

        self::bootKernel();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get('request_stack')->push($request);
    }

    /** @return iterable<string, array{class-string, array<string, mixed>, string|list<string>, list<string>}> */
    public static function selects(): iterable
    {
        yield 'the currencies' => [CurrencyType::class, [], 'EUR', ['EUR']];
        yield 'several currencies' => [CurrencyType::class, ['multiple' => true], ['EUR', 'CHF'], ['EUR', 'CHF']];
        yield 'the routes' => [RouteType::class, [], 'ux_autocomplete', ['ux_autocomplete']];
        yield 'its own choices' => [SelectType::class, ['choices' => ['Small' => 's', 'Large' => 'l']], 'l', ['l']];
    }

    /**
     * @dataProvider selects
     *
     * @param array<string, mixed> $options
     * @param string|list<string>  $sent
     * @param list<string>         $selected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('selects')]
    public function testARefusedFormKeepsTheListAndItsLabels(string $type, array $options, string|array $sent, array $selected): void
    {
        $before = $this->options($this->form($type, $options));
        foreach ($selected as $value) {
            $this->assertArrayHasKey($value, $before);
        }

        $form = $this->form($type, $options);
        $form->submit(['name' => '', 'list' => ['choice' => $sent]]);
        $this->assertFalse($form->isValid());
        $this->assertTrue($form->get('list')->isValid());
        $this->assertSame($sent, $form->get('list')->getData());

        $this->assertSame($before, $this->options($form));
        $this->assertSame($selected, $this->selected($form));
    }

    public function testAValueTheLoaderHasNotIsRefused(): void
    {
        $form = $this->form(CurrencyType::class, []);
        $form->submit(['name' => 'Shop', 'list' => ['choice' => 'NOT A CURRENCY']]);

        $this->assertFalse($form->isValid());
    }

    /** @param array<string, mixed> $options */
    private function form(string $type, array $options): FormInterface
    {
        return static::getContainer()->get('form.factory')->createNamed('refused', FormType::class, null, ['csrf_protection' => false])
            ->add('name', TextType::class, ['constraints' => [new NotBlank()]])
            ->add('list', $type, $options);
    }

    /** @return array<string, string> value => label, as printed */
    private function options(FormInterface $form): array
    {
        $options = [];
        foreach ($form->createView()['list']['choice']->vars['choices'] as $choice) {
            $options[$choice->value] = (string) $choice->label;
        }

        return $options;
    }

    /** @return list<string> */
    private function selected(FormInterface $form): array
    {
        $list = $form->createView()['list']['choice']->vars;

        return array_values(array_filter(array_keys($this->options($form)), static fn (string $value): bool => $list['is_selected']($value, $list['value'])));
    }
}
