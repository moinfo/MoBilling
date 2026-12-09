/**
 * Source data (MoSMS contacts, some Client records) has phone numbers stored
 * in inconsistent formats — "+255.763 969 217", "+1.6517008455", etc. Strips
 * dots/spaces down to a clean "+<digits>" for display. Leaves emails and
 * anything else that doesn't look like a phone number untouched.
 */
export function formatPhoneDisplay(value: string): string {
  if (!/^\+?[0-9][0-9.\s-]*$/.test(value)) {
    return value;
  }
  const digits = value.replace(/[^0-9]/g, '');
  return digits ? `+${digits}` : value;
}
