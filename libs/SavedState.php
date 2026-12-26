<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Puffer leben nur im Arbeitsspeicher. Befundliste und Stand der laufenden Prüfung stehen deshalb
 * zusätzlich in Attributen und überstehen einen Neustart von Symcon und Updates des Moduls.
 */
trait SavedState
{
    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        //Erst jetzt sind Archiv und Variablen sicher da
        if ($Message === IPS_KERNELSTARTED) {
            $this->resumeCheck();
        }
    }

    private function registerSavedState(): void
    {
        $this->RegisterAttributeString('LastCheck', '');
        $this->RegisterAttributeString('Checkpoint', '');
        $this->SetBuffer('Loaded', '');
        $this->SetBuffer('SavedAt', '');
    }

    /**
     * Aus ApplyChanges: Nach einem Neustart die Liste zurückholen. Gelten andere Einstellungen als
     * bei der Prüfung, passen die Befunde nicht mehr und werden verworfen.
     */
    private function restoreState(): void
    {
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $saved = json_decode($this->ReadAttributeString('LastCheck'), true);
        if (!is_array($saved) || $saved['format'] !== self::STATE_FORMAT || $saved['config'] !== $this->configFingerprint()) {
            $this->SetTimerInterval('Check', 0);
            $this->clearCheck();
            $this->SetBuffer('Findings', '[]');
            $this->SetBuffer('LastRange', '');
            $this->SetBuffer('Status', '');
            $this->WriteAttributeString('LastCheck', '');
            $this->SetBuffer('Loaded', '1');
            return;
        }
        if ($this->GetBuffer('Loaded') === '1') {
            //Nichts Wesentliches geändert: Liste und laufende Prüfung bleiben
            return;
        }
        $this->SetBuffer('Findings', json_encode($saved['findings']));
        $this->SetBuffer('LastRange', $saved['range']);
        $this->SetBuffer('Status', $saved['status']);
        $this->SetBuffer('Loaded', '1');
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->resumeCheck();
        }
    }

    /**
     * Setzt eine Prüfung fort, die ein Neustart unterbrochen hat. Nur kurz danach und nur wenige
     * Male, damit eine Prüfung, die Symcon zum Absturz bringt, keine Endlosschleife auslöst.
     */
    private function resumeCheck(): void
    {
        $saved = json_decode($this->ReadAttributeString('Checkpoint'), true);
        if (!is_array($saved) || $this->GetBuffer('Check') !== '') {
            return;
        }
        $pause = time() - $saved['saved'];
        $saved['attempts']++;
        if ($pause > self::RESUME_MAX_AGE || $saved['attempts'] > self::RESUME_ATTEMPTS || $this->getArchiveID() == 0) {
            $this->clearCheck();
            $this->showStatus($this->Translate('The check was interrupted by a restart. Please start it again.'));
            return;
        }
        $this->WriteAttributeString('Checkpoint', json_encode($saved));
        $check = $saved['check'];
        //Die Pause zählt nicht zur Restzeit
        $check['started'] += max(0, $pause);
        $this->SetBuffer('Check', json_encode($check));
        $this->SetBuffer('SavedAt', (string) time());
        $this->updateFields($this->runningFields(true));
        $this->showProgress($check);
        $this->showStatus($this->Translate('The check continues after the restart ...'));
        $this->SetTimerInterval('Check', self::RESUME_DELAY_MS);
    }

    /**
     * Merkt sich den Stand der laufenden Prüfung, dauerhaft nur etwa einmal in der Minute.
     */
    private function saveCheck(array $check, bool $now = false): void
    {
        $this->SetBuffer('Check', json_encode($check));
        if ($now || time() - (int) $this->GetBuffer('SavedAt') >= self::CHECKPOINT_SECONDS) {
            $this->WriteAttributeString('Checkpoint', json_encode(['saved' => time(), 'attempts' => 0, 'check' => $check]));
            $this->SetBuffer('SavedAt', (string) time());
        }
    }

    private function clearCheck(): void
    {
        $this->SetBuffer('Check', '');
        $this->SetBuffer('Current', '');
        $this->WriteAttributeString('Checkpoint', '');
    }

    private function saveFindings(): void
    {
        $this->WriteAttributeString('LastCheck', json_encode([
            'format'   => self::STATE_FORMAT,
            'config'   => $this->configFingerprint(),
            'findings' => $this->loadFindings(),
            'range'    => $this->GetBuffer('LastRange'),
            'status'   => $this->GetBuffer('Check') === '' ? $this->GetBuffer('Status') : ''
        ]));
    }

    /**
     * Nur Einstellungen, von denen die Befunde abhängen, also nicht Formularaufbau oder Journal.
     */
    private function configFingerprint(): string
    {
        return md5(json_encode([
            $this->ReadPropertyBoolean('AutoAll'),
            $this->ReadPropertyString('Variables'),
            $this->ReadPropertyInteger('MaxGap'),
            $this->ReadPropertyFloat('GapMinEnergy'),
            $this->ReadPropertyInteger('InterpolationStep'),
            $this->ReadPropertyFloat('Tolerance'),
            $this->ReadPropertyInteger('MaxExcursionHours')
        ]));
    }
}
