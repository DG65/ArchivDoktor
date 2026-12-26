<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Feste Bereiche des Formulars, wie sie alle DG65-Module haben: Wozu, Neu, Dokumentation und
 * Hilfe, Über dieses Modul. Feste Texte bleiben englisch, die Konsole übersetzt sie selbst
 * über locale.json. Nur Texte mit eingesetzten Werten laufen hier durch Translate().
 */
trait FormPanels
{
    protected function registerPanelAttributes(): void
    {
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean('ForumHintDismissed', false);
    }

    public function AckPurposeIntro()
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
    }

    public function AckForumHint()
    {
        $this->WriteAttributeBoolean('ForumHintDismissed', true);
        $this->UpdateFormField('ForumHintPanel', 'visible', false);
    }

    public function AckNews()
    {
        $this->WriteAttributeString('SeenNews', $this->baseVersion());
        $this->UpdateFormField('NewsPanel', 'visible', false);
    }

    /**
     * Zeigt die letzten drei Versionen mit Neuigkeiten noch einmal.
     */
    public function ShowNews()
    {
        $versions = array_map('strval', array_keys(self::NEWS_VERSIONS));
        usort($versions, 'version_compare');
        $this->WriteAttributeString('SeenNews', $versions[count($versions) - 4] ?? '');
        $this->ReloadForm();
    }

    private function topPanels(): array
    {
        return array_values(array_filter([$this->purposePanel(), $this->newsPanel(), $this->docPanel()]));
    }

    private function purposePanel(): ?array
    {
        if ((bool) $this->ReadAttributeBoolean('PurposeIntroGone')) {
            return null;
        }
        return [
            'type'     => 'ExpansionPanel',
            'name'     => 'PurposeIntroPanel',
            'expanded' => true,
            'caption'  => '👋  What is this module for?',
            'items'    => [
                ['type' => 'Label', 'caption' => 'Archiv-Doktor checks logged variables in the Symcon archive for errors: gaps, outliers and resets of counters, impossible and conspicuous values of measurements.'],
                ['type' => 'Label', 'caption' => 'The benefit: a single wrong value can spoil a daily, monthly or yearly total. You see every finding, decide yourself what is repaired, and can undo every repair.'],
                ['type' => 'Button', 'caption' => 'Got it – don\'t show again', 'onClick' => 'ARDOK_AckPurposeIntro($id);']
            ]
        ];
    }

    private function newsPanel(): ?array
    {
        //Vor der ersten Veröffentlichung gibt es für niemanden etwas Neues
        if (!static::PUBLISHED) {
            return null;
        }
        $seen = (string) $this->ReadAttributeString('SeenNews');
        $pending = array_filter(self::NEWS_VERSIONS, function ($version) use ($seen)
        {
            return version_compare((string) $version, $seen === '' ? '0' : $seen, '>');
        }, ARRAY_FILTER_USE_KEY);
        if (count($pending) == 0) {
            return null;
        }
        uksort($pending, function ($a, $b)
        {
            return version_compare((string) $a, (string) $b);
        });
        $items = [];
        foreach ($pending as $version => $lines) {
            $items[] = ['type' => 'Label', 'caption' => 'Version ' . $version . ':'];
            foreach ($lines as $line) {
                $items[] = ['type' => 'Label', 'caption' => $line];
            }
        }
        $items[] = ['type' => 'Button', 'caption' => 'Got it – don\'t show again', 'onClick' => 'ARDOK_AckNews($id);'];
        return [
            'type'     => 'ExpansionPanel',
            'name'     => 'NewsPanel',
            'expanded' => true,
            'caption'  => sprintf($this->Translate('🆕  New up to version %s'), (string) array_key_last($pending)),
            'items'    => $items
        ];
    }

    private function docPanel(): array
    {
        $library = @IPS_GetLibrary(self::LIBRARY_GUID);
        return [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'caption'  => '📖  Documentation & help',
            'items'    => array_merge([
                ['type' => 'Label', 'caption' => sprintf($this->Translate('Archiv-Doktor version %s (build %s)'), (string) ($library['Version'] ?? '?'), (string) ($library['Build'] ?? '?'))],
                ['type' => 'Label', 'caption' => 'How it works: press "Check now" below, tick findings, look at the preview, repair. The check only reads, nothing is changed without your click.'],
                ['type' => 'Label', 'caption' => 'Clear outliers can be selected with one button. Everything that might be real has to be ticked by hand, and some findings are only notes.'],
                ['type' => 'Label', 'caption' => 'Before every repair the original values go into the journal. "Undo" restores them as long as nobody has changed the archive there since.'],
                ['type' => 'Label', 'caption' => 'After a repair Symcon recalculates the totals of the variable. This runs in the background, until then charts show interim values.'],
                ['type' => 'Label', 'caption' => 'Other modules may store daily values of their own, e.g. a dashboard or an energy management. They can keep showing the old values for repaired days until they rebuild their data.']
            ], !static::PUBLISHED ? [] : [
                ['type' => 'Button', 'caption' => 'To the repository', 'onClick' => "echo '" . self::REPO_URL . "';", 'link' => true],
                ['type' => 'Button', 'caption' => '🆕 Show news again', 'onClick' => 'ARDOK_ShowNews($id);']
            ])
        ];
    }

    /**
     * Bitte um Rückmeldung, Wortlaut in allen DG65-Modulen gleich. Ohne Forum-Thread entfällt sie.
     */
    private function forumPanel(): ?array
    {
        if (static::FORUM_URL === '' || (bool) $this->ReadAttributeBoolean('ForumHintDismissed')) {
            return null;
        }
        return [
            'type'     => 'ExpansionPanel',
            'name'     => 'ForumHintPanel',
            'expanded' => true,
            'caption'  => '💬  Feedback in the Symcon forum',
            'items'    => [
                ['type' => 'Label', 'caption' => 'Archiv-Doktor is in beta — feedback, bugs and wishes are explicitly welcome in the forum thread.'],
                ['type' => 'Button', 'caption' => 'To the forum thread', 'onClick' => "echo '" . static::FORUM_URL . "';", 'link' => true],
                ['type' => 'Button', 'caption' => 'Got it – don\'t show again', 'onClick' => 'ARDOK_AckForumHint($id);']
            ]
        ];
    }

    private function licensePanel(): array
    {
        return [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'caption'  => '🧡  About this module',
            'items'    => array_values(array_filter([
                ['type' => 'Label', 'caption' => 'Born out of genuine enthusiasm for my own installation — and a few evenings of typing. Still: hobby software or not, this is intellectual property and real work went into it.'],
                ['type' => 'Label', 'caption' => 'License: PolyForm Noncommercial 1.0.0 — free for private and non-commercial use; commercial use requires a separate license from the rights holder.'],
                static::PUBLISHED ? ['type' => 'Button', 'caption' => 'View license text', 'onClick' => "echo '" . self::REPO_URL . "/blob/main/LICENSE';", 'link' => true] : null,
                ['type' => 'Label', 'caption' => 'Commercial use or questions about the license? Just get in touch: dietmar@gureth.eu'],
                ['type' => 'Label', 'caption' => 'Do you like the module and would like to leave something anyway? I am happy about a small donation — completely voluntary, nothing required in return.'],
                ['type' => 'Button', 'caption' => '☕  Donate via PayPal', 'onClick' => "echo 'https://paypal.me/DietmarGureth';", 'link' => true]
            ]))
        ];
    }

    private function baseVersion(): string
    {
        $library = @IPS_GetLibrary(self::LIBRARY_GUID);
        return (string) preg_replace('/-.*$/', '', (string) ($library['Version'] ?? ''));
    }
}
