<?php

namespace Base\Form\Type;

use Base\Database\Attribute\Uploader;
use Base\Database\Mapping\MetadataManipulator as ClassMetadataManipulator;
use Base\Entity\Layout\Setting;
use Base\Entity\Layout\SettingIntl;
use Base\Field\Type\AvatarType;
use Base\Field\Type\BooleanType;
use Base\Field\Type\DateTimePickerType;
use Base\Field\Type\FileType;
use Base\Field\Type\ImageType;
use Base\Field\Type\TranslationType;
use Base\Form\Common\AbstractType;
use Base\Form\FormTypes;
use Base\Service\Localizer;
use Base\Service\LocalizerInterface;
use Base\Service\ParameterBagInterface;
use Base\Service\SecurityPolicy;
use Base\Service\SettingBag;
use Base\Service\SettingBagInterface;
use Omnibridge\Persistence\UnitOfWork;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\OptionsResolver\OptionsResolver;

// The alias this class is typed on (the core's MetadataManipulator on 5.x, Doctrine's on 4.x), defined when this file
// is loaded: a type check never autoloads, and BaseBundle.php, which defines it too, is not every application's
// (a 4.x one registers the core's Base\BaseBundle; plan "omnibase agnostic", step B3).
class_exists(ClassMetadataManipulator::class);

class LayoutSettingListType extends AbstractType implements DataMapperInterface
{
    protected SettingBagInterface $settingBag;

    protected LocalizerInterface $localizer;

    protected ClassMetadataManipulator $classMetadataManipulator;

    /**
     * @param UnitOfWork|null            $unitOfWork     the persistence chosen, which reads again the settings a refused form wrote on
     * @param SecurityPolicy|null        $securityPolicy the account security in force while its switches have no stored value
     * @param ParameterBagInterface|null $parameterBag   the access restriction in force while its switches have none
     */
    public function __construct(
        SettingBag $settingBag,
        Localizer $localizer,
        ClassMetadataManipulator $classMetadataManipulator,
        private readonly ?UnitOfWork $unitOfWork = null,
        private readonly ?SecurityPolicy $securityPolicy = null,
        private readonly ?ParameterBagInterface $parameterBag = null,
    ) {
        $this->settingBag = $settingBag;
        $this->localizer = $localizer;
        $this->classMetadataManipulator = $classMetadataManipulator;
    }

    public function getBlockPrefix(): string
    {
        return '_base_' . StringUtil::fqcnToBlockPrefix(static::class) ?: '';
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'fields' => [],
            'fields[single_locale]' => [],
            'excluded_fields' => [],
            'locale' => null,
            'attr' => [
                'class' => 'needs-validation',
            ],
        ]);
    }

    /**
     * @param $data
     * @param $from
     * @param $to
     * @return array
     * @throws \Exception
     */
    public function getFormattedData($data, $from = '.', $to = '-')
    {
        $newData = [];
        if (!$data) {
            return [];
        } elseif (is_associative($data)) {
            foreach ($data as $name => $value) {
                $newData[str_replace($from, $to, $name)] = $value;
            }
        } elseif (is_subclass_of($data, SettingBag::class)) {
            foreach ($data->all() as $setting) {
                $newData[str_replace($from, $to, $setting->getPath())] = $setting->getValue();
            }
        } elseif (is_subclass_of($data, Setting::class)) {
            $newData[str_replace($from, $to, $data->getPath())] = $data->getValue();
        } else {
            throw new \Exception('Unexpected data provided (expecting either associative array, Setting or BaseSetting)');
        }

        return $newData;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->setDataMapper($this);

        // Upload fields that were already holding a file when the page was
        // drawn, keyed by the SettingIntl carrying them. See the POST_SUBMIT
        // listener at the end of this method for what it is for.
        $storedUploads = [];

        // What each setting nothing is stored for is shown as, by its path:
        // the value in force of a switch, else off. See the last listener.
        $shownUnstored = [];

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($options, &$storedUploads, &$shownUnstored) {
            $settingBag = [];

            $formattedFields = $this->getFormattedData($options['fields']);
            foreach ($formattedFields as $formattedField => $fieldOptions) {
                $field = str_replace('-', '.', $formattedField);

                $settingBag[$formattedField] = $this->settingBag->getRawScalar($field, false) ?? new \App\Entity\Layout\Setting($field);
            }

            $fields = ['value' => null];

            $unvData = [];
            $intlData = [];

            foreach ($settingBag as $formattedField => $setting) {
                // Exclude requested fields
                $field = str_replace('-', '.', $formattedField);
                if (in_array($field, $options['excluded_fields'])) {
                    continue;
                }

                // Set field options
                $fieldOptions = $options['fields'][$field];
                $fieldOptions['attr'] = $opts['attr'] ?? [];
                $fieldOptions['form_type'] = $fieldOptions['form_type'] ?? TextType::class;

                // Set default label
                if (!array_key_exists('label', $fieldOptions)) {
                    $label = explode('-', trim(str_lstrip($formattedField, ['app-settings', 'base-settings']), ' -'));

                    // Split camelCase/PascalCase too, not just the "-" and
                    // "_" separators below: a path segment written as one
                    // run of words ("exchangeRatesApi", "APIKeyLabel")
                    // otherwise reached the form as a single unreadable
                    // token. Two passes are needed - the first breaks a
                    // lower/digit -> upper boundary ("exchangeRates" =>
                    // "exchange Rates"), the second the acronym -> word one
                    // ("APIKey" => "API Key"), which the first cannot see
                    // because both characters around it are uppercase.
                    $label = array_map(
                        static fn (string $part): string => preg_replace('/\s+/', ' ', trim(preg_replace(
                            ['/(?<=[a-z0-9])([A-Z])/', '/(?<=[A-Z])([A-Z][a-z])/'],
                            ' $1',
                            $part
                        ))),
                        $label
                    );

                    $fieldOptions['label'] = $setting->getLabel() ?? mb_ucwords(str_replace('_', ' ', implode(' - ', $label)));
                }

                $isUpload = FormTypes::in($fieldOptions['form_type'], [FileType::class, ImageType::class, AvatarType::class]);
                if ($isUpload) {
                    $fieldOptions['max_size'] = $fieldOptions['max_size'] ?? Uploader::getMaxFilesize(SettingIntl::class, 'value');
                    $fieldOptions['mime_types'] = $fieldOptions['mime_types'] ?? Uploader::getMimeTypes(SettingIntl::class, 'value');
                    // THIS setting's own stored value, not $settingValue -
                    // that variable is assigned in the per-locale loop
                    // further down, so reading it here picked up whatever
                    // the PREVIOUS setting in this same loop happened to
                    // leave behind. empty_data is what a file field binds
                    // when no new file is chosen, so on a plain Save every
                    // untouched upload field adopted another setting's
                    // value: reported live, the site logo came back holding
                    // "image.webp" while an unrelated redirect setting came
                    // back holding the logo's URL.
                    $ownValue = null;
                    foreach ($setting->getTranslations() as $ownTranslation) {
                        $ownValue = $ownTranslation->getValue();
                        if (null !== $ownValue) {
                            break;
                        }
                    }
                    $fieldOptions['empty_data'] = $ownValue ?? '';
                }

                if (!array_key_exists('help', $fieldOptions)) {
                    $fieldOptions['help'] = $setting->getHelp() ?? '';
                }
                if (!array_key_exists('disabled', $fieldOptions)) {
                    $fieldOptions['disabled'] = $setting->isLocked() ?? false;
                }

                //
                // Check if expected to be translatable
                $isTranslatable = $fieldOptions['translatable'] ?? false;
                $fieldOptions = array_key_removes($fieldOptions, 'translatable');

                $translations = $setting->getTranslations();
                if (!$this->isStored($translations)) {
                    if (FormTypes::in($fieldOptions['form_type'], [BooleanType::class, CheckboxType::class]) && null !== $inForce = $this->inForce($field)) {
                        $fieldOptions += ['data' => $inForce];
                    }
                    $shownUnstored[$field] = $fieldOptions['data'] ?? false;
                }

                $fields['value'][$formattedField] = $fieldOptions;

                foreach ($translations as $locale => $settingTranslation) {
                    $settingValue = $settingTranslation->getValue();

                    if ($isUpload && is_string($settingValue) && '' !== $settingValue) {
                        $storedUploads[spl_object_id($settingTranslation)] = [
                            'translation' => $settingTranslation,
                            'raw' => $settingTranslation->getValueRaw(),
                            'displayed' => basename($settingValue),
                        ];
                    }

                    if (FormTypes::same($fieldOptions['form_type'], DateTimePickerType::class)) {
                        // A value that already is a date is kept: the SettingIntl is the one the
                        // setting bag holds, converted by a form built before this one.
                        $datetime = $settingValue instanceof \DateTimeInterface ? $settingValue : null;
                        if (null === $datetime && is_string($settingValue)) {
                            $datetime = new \DateTime($settingValue);
                        }

                        $settingTranslation->setValue($datetime);
                    } elseif (FormTypes::same($fieldOptions['form_type'], CheckboxType::class)) {
                        $bool = !empty($settingValue) && '0' != $settingValue;
                        $settingTranslation->setValue($bool);
                    }
                }

                if ($isTranslatable) {
                    $intlData[$formattedField] = $translations;
                } else {
                    $unvData[$formattedField] = $translations;
                }
            }

            $form = $event->getForm();
            if ($intlData) {
                $form->add('intl', TranslationType::class, [
                    'fields' => $fields,
                    'autoload' => false,
                    'multiple' => true,
                    'required_locales' => [$this->localizer->getDefaultLocale()],
                    'translation_class' => SettingIntl::class,
                ]);

                $form->get('intl')->setData($intlData);
            }

            if ($unvData) {
                $form->add('unv', TranslationType::class, [
                    'fields' => $fields,
                    'autoload' => false,
                    'multiple' => true,
                    'locale' => $this->localizer->getDefaultLocale(),
                    'single_locale' => true,
                    'translation_class' => SettingIntl::class,
                ]);

                $form->get('unv')->setData($unvData);
            }

            if (count($fields) > 0) {
                $form->add('valid', SubmitType::class, ['attr' => ['class' => 'btn btn-primary'], 'translation_domain' => 'controllers', 'label_format' => 'admin_settings.valid']);
            }
        });

        // Put back the upload references that a plain Save would otherwise
        // erase.
        //
        // A file-backed setting is STORED as its upload uuid but READ BACK as
        // the resolved public path - SettingIntl::getValue() runs it through
        // Uploader::getPublic() - and FileType renders that path as a hidden
        // input holding only its basename. Submitting the page therefore
        // hands the field's own display name back as if it were a new value,
        // and the child data mapper writes it straight onto the SettingIntl.
        // Saving /admin/settings without touching the logo replaced
        // "c241f214-dc84-4b36-9cd9-8e16f6972f51" with "image.webp", and the
        // site logo was gone.
        //
        // Nothing was uploaded in that case, so there is nothing to save:
        // whenever a field comes back holding exactly the name it was drawn
        // with, restore the stored reference. A real upload arrives as a
        // different name (or as a File) and is left alone; clearing a field
        // submits nothing and is left alone too, so deleting a logo still
        // works.
        $builder->addEventListener(FormEvents::POST_SUBMIT, function () use (&$storedUploads) {
            foreach ($storedUploads as $stored) {
                $current = $stored['translation']->getValueRaw();
                if (!is_string($current) || $current !== $stored['displayed'] || $current === $stored['raw']) {
                    continue;
                }

                $stored['translation']->setValue($stored['raw']);
            }
        });

        // A switch nothing is stored for, sent back as it was shown, is still
        // stored nowhere.
        //
        // An unticked box sends nothing, and reads as false: saving the page
        // without touching it stored "off" for every switch it draws, those
        // that are on by default included - two-factor authentication and
        // passkeys were taken from every account by a superadmin correcting
        // the site's title. A stored value always wins: a switch turned off is
        // stored off, and stays so (mapFormsToData()).
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use (&$shownUnstored) {
            $settings = $event->getData();
            foreach ($shownUnstored as $path => $shown) {
                $setting = \is_array($settings) ? $settings[$path] ?? null : null;
                if (!\is_bool($shown) || !$setting instanceof Setting) {
                    continue;
                }

                // One language changed: each says its own value from then on.
                $sent = array_filter($setting->getTranslations()->toArray(), static fn (SettingIntl $translation): bool => null !== $translation->getValueRaw());
                foreach ($sent as $translation) {
                    if ($shown !== $translation->getValueRaw()) {
                        continue 2;
                    }
                }
                foreach ($sent as $translation) {
                    $translation->setValue(null);
                }
            }
        });
    }

    /**
     * What holds while a switch has no stored value, for those of omnibase's own that may then be on; null for the
     * others, which are off. SecurityPolicy answers its defaults (the rest of the account security is off by default),
     * the configuration the access restriction.
     */
    private function inForce(string $path): ?bool
    {
        $restriction = 'base.settings.access_restriction.';

        return match ($path) {
            SecurityPolicy::TWO_FACTOR => $this->securityPolicy?->isTwoFactorAvailable(),
            SecurityPolicy::PASSKEYS => $this->securityPolicy?->arePasskeysAvailable(),
            $restriction.'public_access', $restriction.'user_access', $restriction.'admin_access' => null === $this->parameterBag ? null
                : filter_var($this->parameterBag->get('base.access_restriction.'.substr($path, \strlen($restriction))), \FILTER_VALIDATE_BOOLEAN),
            default => null,
        };
    }

    /** @param iterable<SettingIntl> $translations */
    private function isStored(iterable $translations): bool
    {
        foreach ($translations as $translation) {
            if (null !== $translation->getValueRaw()) {
                return true;
            }
        }

        return false;
    }

    /**
     * A submitted form shown again was not saved: what was typed stays on the page, and leaves the settings.
     *
     * The form writes on the very entities the setting bag reads. Drawing the page of a refused form reads
     * settings too (the site's name, its icon), so the bag compiled its snapshot from them and kept it: the
     * public pages showed the refused phone number or IBAN until the next save, and any flush later in the
     * request would have written them. The fields' views are complete here, their values copied: the entities
     * go back to what is stored.
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        parent::finishView($view, $form, $options);

        if (!$form->isSubmitted() || null === $this->unitOfWork || !$this->settingBag instanceof SettingBag) {
            return;
        }

        foreach (array_keys($options['fields']) as $path) {
            $setting = $this->settingBag->getRawScalar($path);
            foreach ($setting?->getTranslations()->toArray() ?? [] as $translation) {
                if ($this->unitOfWork->isNew($translation)) {
                    $setting->removeTranslation($translation);
                } else {
                    $this->unitOfWork->refresh($translation);
                }
            }
        }

        $this->settingBag->clearAll();
    }

    /**
     * @param $viewData
     * @param \Traversable $forms
     * @return void
     */
    public function mapDataToForms($viewData, \Traversable $forms): void
    {
    }

    /**
     * @param \Traversable $forms
     * @param $viewData
     * @return void
     * @throws \Exception
     */
    public function mapFormsToData(\Traversable $forms, &$viewData): void
    {
        foreach (iterator_to_array($forms) as $formName => $form) {
            if ('valid' == $formName) {
                continue;
            } elseif ('intl' == $formName || 'unv' == $formName) {
                foreach ($form->getData() as $formattedField => $translations) {
                    $field = str_replace('-', '.', $formattedField);
                    foreach ($translations as $locale => $translation) {
                        $viewData[$field] = $viewData[$field] ?? $this->settingBag->getRawScalar($field) ?? new \App\Entity\Layout\Setting($field);
                        if ($viewData[$field]->isLocked()) {
                            throw new \Exception('Setting "' . $viewData[$field]->getPath() . '" is locked, you cannot edit this variable.');
                        }

                        // A BOOLEAN is never "empty" here. `[] == false` is
                        // true in PHP, so the old `[] == $value` guard
                        // rewrote every switch saved as OFF to NULL - and a
                        // null setting is *unset*, so it falls back to its
                        // code-defined default, silently re-enabling what
                        // the operator had just turned off. Empty
                        // string/array still normalise to null, which is
                        // what the guard was for (clearing a text or
                        // multi-value field unsets it).
                        if (!\is_bool($translation->getValue()) && [] == $translation->getValue()) {
                            $translation->setValue(null);
                        }
                        $viewData[$field]->translate($locale)->setValue($translation->getValue() ?? null);
                    }
                }
            } else {
                $field = str_replace('-', '.', $formName);
                if (!$viewData[$formName] instanceof Setting) {
                    $viewData[$formName] = $viewData[$formName] ?? new \App\Entity\Layout\Setting($formName);
                }

                if ($viewData[$formName]->isLocked()) {
                    throw new \Exception('Setting "' . $viewData[$formName]->getPath() . '" is currently locked.');
                }

                $translation = $form->getViewData();
                $locale = $translation->getLocale();

                if ([] == $translation->getValue()) {
                    $translation->setValue(null);
                }
                $viewData[$formName]->translate($locale)->setValue($translation->getValue() ?? null);
            }
        }
    }
}
