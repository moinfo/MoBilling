import { Modal, Stack, Text, Divider, Button, Group, CopyButton, ScrollArea } from '@mantine/core';
import { IconCopy, IconCheck } from '@tabler/icons-react';
import { WhatsappContact } from '../../api/whatsappContacts';

interface Props {
  contact: WhatsappContact | null;
  onClose: () => void;
}

/**
 * One fixed, general script — not generated per contact (no AI/API call). Only the
 * greeting line is personalized, from data already on the contact (name, services),
 * so there is nothing to wait for or pay per use.
 */
function buildScript(c: WhatsappContact): string {
  const name = c.name?.trim() || 'Mteja';
  const serviceLine = c.services && c.services.length
    ? c.services.join(', ')
    : 'huduma uliyoitaja kwenye WhatsApp';

  return `UFUNGUZI
"Habari ${name}, jina langu ni [JINA LAKO] kutoka Moinfotech/MoBilling. Nimeona ulituma ujumbe WhatsApp ukihitaji ${serviceLine}. Je, ni muda mzuri kuongea kwa dakika chache?"

(Akikubali, endelea. Akisema sio muda mzuri — muulize ni saa ngapi unaweza kumpigia tena, kisha funga simu kwa heshima.)

KUELEWA MAHITAJI
- "Unahitaji ${serviceLine} kwa ajili ya nini hasa — biashara mpya, kubadilisha mtoa huduma wa sasa, au kuongeza huduma?"
- "Je, una jina/domain tayari ulilokusudia, au unahitaji tukusaidie kuchagua?"
- "Ni lini ungependa huduma hii ianze kutumika?"
(Sikiliza kwa makini — majibu haya ndiyo yatakayokuongoza kwenye hoja gani ya kusisitiza chini.)

FAIDA ZA MOINFOTECH / MOBILLING (chagua zinazomhusu)
- Tumekuwa kwenye soko zaidi ya miaka 13, tunatambuliwa na TCRA.
- Malipo rahisi — M-Pesa, Tigo Pesa/Mixx, au kadi — bila usumbufu wa benki.
- Uanzishaji wa haraka — mara nyingi siku hiyo hiyo baada ya malipo.
- Support ya karibu (simu/WhatsApp), si call center ya nje.
- Kuhamisha (migration) kutoka mtoa huduma mwingine bure, bila "downtime" ndefu.

KUSHUGHULIKIA PINGAMIZI
"Ni ghali" →
  "Naelewa. Bei yetu haina VAT iliyofichwa, na inajumuisha support ya moja kwa moja — si bei tu bila msaada. Tukilinganisha na thamani unayopata, ni sawasawa. Tunaweza pia kuangalia mpango unaokufaa zaidi."

"Nitafikiria kwanza" →
  "Ni sawa kabisa. Ni nini hasa kinachokufanya usite — bei, muda, au kitu kingine? (Shughulikia hilo moja kwa moja.) Nikikutumia maelezo kwenye WhatsApp sasa hivi, utaweza kuamua leo au kesho?"

"Tayari nina mtoa huduma mwingine" →
  "Vizuri — ni nini hakikuridhishi kwa huduma ya sasa? Tunaweza kuhamisha (transfer/migrate) bila wewe kupoteza chochote, na mara nyingi bila gharama ya ziada."

"Sina pesa kwa sasa" →
  "Naelewa. Ni lini ungependa nikukumbushe tena — wiki hii au mwezi ujao? Nitakutumia kumbukumbu kwenye WhatsApp siku hiyo."

KUFUNGA MAUZO
- "Kama ni sawa, nitakutumia link ya kulipia kwenye WhatsApp hii hii sasa hivi ili tuanze."
- Akikubali: tengeneza order/invoice na mtumie link ya kulipia (tumia "Create Invoice" kwenye ukurasa huu).
- Akitaka muda: panga tarehe maalum ya kumpigia tena (tumia "Log Call / Follow-up") — usiache bila tarehe.

MWISHO
"Asante sana kwa muda wako, ${name}. Nitakutumia maelezo/kumbukumbu kwenye WhatsApp. Karibu sana kwa maswali yoyote."`;
}

export default function CallScriptModal({ contact, onClose }: Props) {
  if (!contact) return null;
  const script = buildScript(contact);

  return (
    <Modal opened={!!contact} onClose={onClose} title={`Call Script — ${contact.name}`} size="lg">
      <Stack gap="sm">
        <Text size="xs" c="dimmed">
          Script ya jumla ya kupiga simu — si maalum kwa mazungumzo yake ya WhatsApp, bali mwongozo wa jumla wa
          jinsi ya kuongea na kumshawishi mteja.
        </Text>
        <ScrollArea.Autosize mah={480} type="auto">
          <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{script}</Text>
        </ScrollArea.Autosize>
        <Divider />
        <Group justify="flex-end">
          <CopyButton value={script}>
            {({ copied, copy }) => (
              <Button variant="light" color={copied ? 'green' : 'blue'}
                leftSection={copied ? <IconCheck size={16} /> : <IconCopy size={16} />} onClick={copy}>
                {copied ? 'Copied' : 'Copy script'}
              </Button>
            )}
          </CopyButton>
          <Button variant="default" onClick={onClose}>Close</Button>
        </Group>
      </Stack>
    </Modal>
  );
}
