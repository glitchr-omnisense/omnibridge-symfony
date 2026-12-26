<?php

namespace Omnibridge\Symfony\Tests\Omnibase;

use Base\Field\Type\BooleanType;
use Base\Field\Type\DateTimePickerType;
use Base\Field\Type\FileType;
use Base\Field\Type\ImageType;
use Base\Form\FormTypes;
use Base\Form\Type\LayoutSettingListType;
use Base\Service\SecurityPolicy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * The settings form (omnibase/admin's /admin/settings): a setting declared with ImageType or FileType gets the upload
 * options, one with DateTimePickerType the date conversion, and a plain Save submits the stored data (1.x proved the
 * same under the former names, Base\Field\Type\X, which omnisense/omnibase 6.0 no longer declares). And a date setting the bag already holds as a date
 * (a form built before in the same request) stays that date. A refused form shown again keeps what was typed on the
 * page and leaves the settings as they are stored. A switch nothing is stored for is shown as what holds, and is
 * stored only once somebody changes it.
 *
 * Needs the core and a host kernel: run in the omnibase harness, where omnibridge/symfony is the
 * checkout (compose.checkouts.yml); skipped by this package's own suite, which installs no core.
 */
class LayoutSettingListTypeTest extends KernelTestCase
{
    private const IMAGE = 'app.settings.layout_setting_list_test.image';
    private const DATE = 'app.settings.layout_setting_list_test.date';
    private const STORED_DATE = '2026-11-14 10:30:00';
    private const PHONE = 'app.settings.layout_setting_list_test.phone';
    private const ACCOUNT = 'app.settings.layout_setting_list_test.account';
    private const SWITCH = 'app.settings.layout_setting_list_test.switch';

    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists('Base\\Service\\SettingBag')) {
            self::markTestSkipped('Requires omnisense/omnibase and a host application kernel (the omnibase harness).');
        }

        self::bootKernel();
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'image' => ['\\Base\\Field\\Type\\ImageType', ImageType::class];
        yield 'file' => ['\\Base\\Field\\Type\\FileType', FileType::class];
        yield 'date time picker' => ['\\Base\\Field\\Type\\DateTimePickerType', DateTimePickerType::class];
    }

    /** @dataProvider names */
    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function testANameWithOrWithoutItsLeadingBackslash(string $former, string $new): void
    {
        $this->assertTrue(FormTypes::same($former, $new));
        $this->assertTrue(FormTypes::same($new, $former));
        $this->assertTrue(FormTypes::same('\\'.$former, $new));
        $this->assertTrue(FormTypes::in($former, [TextType::class, $new]));
        $this->assertFalse(FormTypes::same($former, TextType::class));
        $this->assertFalse(FormTypes::same(null, $new));
        $this->assertSame($new, FormTypes::declared($former), 'without its leading backslash');
        $this->assertSame(TextType::class, FormTypes::declared(TextType::class));
    }

    public function testAnUploadSettingGetsItsOptions(): void
    {
        foreach ([ImageType::class, FileType::class] as $type) {
            $this->store();
            $value = $this->value($this->form($type, DateTimePickerType::class), self::IMAGE);
            $this->assertSame($type, \get_class($value->getConfig()->getType()->getInnerType()));
            $options = array_intersect_key($value->getConfig()->getOptions(), array_flip(['max_size', 'mime_types', 'empty_data']));

            $this->assertNotNull($options['max_size'], $type.' gets the upload options');
            $this->assertSame('logo.png', $options['empty_data'], 'its own stored value, what a plain Save binds');
        }
    }

    public function testADateSettingIsConverted(): void
    {
        $this->store();
        $date = $this->value($this->form(ImageType::class, DateTimePickerType::class), self::DATE)->getData();

        $this->assertInstanceOf(\DateTimeInterface::class, $date);
        $this->assertSame(self::STORED_DATE, $date->format('Y-m-d H:i:s'));
    }

    public function testAPlainSaveSubmitsTheStoredData(): void
    {
        $this->store();
        $form = $this->form(ImageType::class, DateTimePickerType::class);
        $form->submit($this->displayed($form->createView()));
        $this->assertTrue($form->isSubmitted());

        $data = [];
        foreach ($form->getData() as $path => $setting) {
            $value = $setting->translate($this->locale())->getValue();
            $data[$path] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
        }
        ksort($data);

        $this->assertSame([self::DATE, self::IMAGE], array_keys($data));
        $this->assertSame(self::STORED_DATE, $data[self::DATE]);
    }

    public function testADateTheBagAlreadyHoldsAsADateIsKept(): void
    {
        foreach ([DateTimePickerType::class] as $type) {
            $this->store();
            // The first form converts the stored string on the SettingIntl the bag holds; the second
            // reads that same SettingIntl, a DateTime now (two forms of one request, a page and its
            // quick settings).
            $first = $this->value($this->form(ImageType::class, $type), self::DATE)->getData();
            $second = $this->value($this->form(ImageType::class, $type), self::DATE)->getData();

            $this->assertInstanceOf(\DateTimeInterface::class, $first, $type);
            $this->assertInstanceOf(\DateTimeInterface::class, $second, $type.': a DateTime is kept, not set to null');
            $this->assertSame(self::STORED_DATE, $second->format('Y-m-d H:i:s'), $type);
        }
    }

    public function testARefusedFormShownAgainLeavesTheSettings(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $bag = static::getContainer()->get('Base\\Service\\SettingBag');
        $bag->set(self::PHONE, '03 88 00 00 00');
        $bag->set(self::ACCOUNT, null);

        $form = static::getContainer()->get('form.factory')->create(LayoutSettingListType::class, null, [
            'csrf_protection' => false,
            'fields' => [
                self::PHONE => ['form_type' => TextType::class],
                self::ACCOUNT => ['form_type' => TextType::class, 'constraints' => [new Regex('/^FR[0-9]{25}$/')]],
            ],
        ]);
        $typed = $this->displayed($form->createView());
        $typed['unv'][$this->locale()]['_collection'][str_replace('.', '-', self::PHONE)]['value'] = '03 99 99 99 99';
        $typed['unv'][$this->locale()]['_collection'][str_replace('.', '-', self::ACCOUNT)]['value'] = 'FR00 1111';
        $form->submit($typed);
        $this->assertFalse($form->isValid(), 'the account number is refused');

        $view = $form->createView();
        foreach ([self::PHONE => '03 99 99 99 99', self::ACCOUNT => 'FR00 1111'] as $path => $value) {
            $field = $view['unv'][$this->locale()]['_collection'][str_replace('.', '-', $path)]['value'];
            $this->assertSame($value, $field->vars['value'], 'what was typed is shown again');
        }

        // What the page around the form reads, and keeps for every other page: the setting stored, and the one that is not.
        $this->assertSame('03 88 00 00 00', $bag->getScalar(self::PHONE));
        $this->assertNull($bag->getScalar(self::ACCOUNT));

        // A flush later in the request (a visit counted, a connection dated) writes nothing of it.
        static::getContainer()->get('Omnibridge\\Persistence\\UnitOfWork')->flush();
        self::ensureKernelShutdown();
        self::bootKernel();
        $bag = static::getContainer()->get('Base\\Service\\SettingBag');
        $bag->clearAll();
        $this->assertSame('03 88 00 00 00', $bag->getScalar(self::PHONE));
        $this->assertNull($bag->getScalar(self::ACCOUNT));
    }

    public function testASwitchNothingIsStoredForIsStoredOnceItIsChanged(): void
    {
        $switches = [SecurityPolicy::TWO_FACTOR => true, SecurityPolicy::TWO_FACTOR_MANDATORY => false, self::SWITCH => false];
        $this->assertSame($switches, $this->shown(null), 'the policy\'s defaults, and off');

        $form = $this->switches();
        $form->submit($this->displayed($form->createView()));
        foreach (array_keys($switches) as $path) {
            $this->assertNull($form->getData()[$path]->translate($this->locale())->getValueRaw(), $path.' was left as shown');
        }

        $form = $this->switches();
        $form->submit($this->ticked([self::SWITCH]));
        $this->assertFalse($form->getData()[SecurityPolicy::TWO_FACTOR]->translate($this->locale())->getValueRaw(), 'turned off');
        $this->assertTrue($form->getData()[self::SWITCH]->translate($this->locale())->getValueRaw(), 'turned on');
    }

    public function testAStoredSwitchKeepsItsValue(): void
    {
        foreach ([true, false] as $value) {
            $this->assertSame([SecurityPolicy::TWO_FACTOR => $value, SecurityPolicy::TWO_FACTOR_MANDATORY => $value, self::SWITCH => $value], $this->shown($value));

            $form = $this->switches();
            $form->submit($this->displayed($form->createView()));
            foreach ($form->getData() as $path => $setting) {
                $this->assertSame($value, $setting->translate($this->locale())->getValueRaw(), $path);
            }
        }
        $this->shown(null);
    }

    public function testATranslatableSwitchIsStoredInEveryLanguageOnceOneChanges(): void
    {
        $this->shown(null);
        $form = $this->switches(['translatable' => true]);
        $form->submit($sent = $this->displayed($form->createView()));
        $values = static fn (FormInterface $form): array => array_filter(array_map(static fn ($translation) => $translation->getValueRaw(), $form->getData()[self::SWITCH]->getTranslations()->toArray()), 'is_bool');
        $this->assertSame([], $values($form));

        $form = $this->switches(['translatable' => true]);
        $form->submit(array_replace_recursive(\is_array($sent) ? $sent : [], ['intl' => [$this->locale() => ['_collection' => [str_replace('.', '-', self::SWITCH) => ['value' => '1']]]]]));
        $stored = $values($form);
        $this->assertTrue($stored[$this->locale()]);
        unset($stored[$this->locale()]);
        $this->assertNotContains(true, $stored);
        $this->assertNotSame([], $stored, 'the other languages say off, and do not follow the one turned on');
    }

    /**
     * The three switches as the page shows them, on a fresh kernel, once $value is stored for each (null: nothing).
     *
     * @return array<string, bool>
     */
    private function shown(?bool $value): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $bag = static::getContainer()->get('Base\\Service\\SettingBag');
        foreach ([SecurityPolicy::TWO_FACTOR, SecurityPolicy::TWO_FACTOR_MANDATORY, self::SWITCH] as $path) {
            $bag->set($path, $value);
        }

        $view = $this->switches()->createView();
        $shown = [];
        foreach ([SecurityPolicy::TWO_FACTOR, SecurityPolicy::TWO_FACTOR_MANDATORY, self::SWITCH] as $path) {
            $shown[$path] = $view['unv'][$this->locale()]['_collection'][str_replace('.', '-', $path)]['value']->vars['checked'];
        }

        return $shown;
    }

    /** @param array<string, mixed> $options the options of the switch that is nobody's of omnibase's own */
    private function switches(array $options = []): FormInterface
    {
        return static::getContainer()->get('form.factory')->create(LayoutSettingListType::class, null, [
            'csrf_protection' => false,
            'fields' => [
                SecurityPolicy::TWO_FACTOR => ['form_type' => BooleanType::class],
                SecurityPolicy::TWO_FACTOR_MANDATORY => ['form_type' => BooleanType::class],
                self::SWITCH => ['form_type' => BooleanType::class] + $options,
            ],
        ]);
    }

    /**
     * What a browser sends once only these switches are ticked.
     *
     * @param list<string> $paths
     *
     * @return array<string, mixed>
     */
    private function ticked(array $paths): array
    {
        $collection = [];
        foreach ($paths as $path) {
            $collection[str_replace('.', '-', $path)] = ['value' => '1'];
        }

        return ['unv' => [$this->locale() => ['_collection' => $collection]]];
    }

    /** The two settings stored, read by a fresh kernel (a form converts the SettingIntl it is given). */
    private function store(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $bag = static::getContainer()->get('Base\\Service\\SettingBag');
        $bag->set(self::IMAGE, 'logo.png');
        $bag->set(self::DATE, self::STORED_DATE);
    }

    private function locale(): string
    {
        return static::getContainer()->get('Base\\Service\\Localizer')->getDefaultLocale();
    }

    private function form(string $image, string $date): FormInterface
    {
        return static::getContainer()->get('form.factory')->create(LayoutSettingListType::class, null, [
            'csrf_protection' => false,
            'fields' => [
                self::IMAGE => ['form_type' => $image],
                self::DATE => ['form_type' => $date],
            ],
        ]);
    }

    /** The field holding a setting's value (unv > locale > _collection > setting > value). */
    private function value(FormInterface $form, string $path): FormInterface
    {
        return $form->get('unv')->get($this->locale())->get('_collection')->get(str_replace('.', '-', $path))->get('value');
    }

    /**
     * What the browser sends back for a page drawn from $view and saved untouched.
     *
     * @return array<string, mixed>|string|null
     */
    private function displayed(FormView $view): array|string|null
    {
        if (!$view->vars['compound']) {
            if (\in_array('checkbox', $view->vars['block_prefixes'], true)) {
                return $view->vars['checked'] ? (string) $view->vars['value'] : null;
            }

            return \is_scalar($view->vars['value']) ? (string) $view->vars['value'] : null;
        }

        $data = [];
        foreach ($view->children as $name => $child) {
            if (\in_array('submit', $child->vars['block_prefixes'], true)) {
                continue;
            }
            $value = $this->displayed($child);
            if (null !== $value) {
                $data[$name] = $value;
            }
        }

        return $data;
    }
}
