import api from './axios';

export type WaMessageDirection = 'in' | 'out';
export type WaMessageSource = 'customer' | 'biz_app' | 'api' | 'history';

export interface WhatsappMessage {
  id: string;
  wa_message_id: string;
  direction: WaMessageDirection;
  source: WaMessageSource;
  msg_type: string | null;
  body: string | null;
  caption: string | null;
  media_id: string | null;
  media_mime: string | null;
  status: string | null;
  is_history: boolean;
  wa_timestamp: string;
}

export const getContactMessages = (contactId: string) =>
  api.get<WhatsappMessage[]>(`/whatsapp-contacts/${contactId}/messages`);

// Meta's media_id only resolves to a short-lived, auth-required URL -- the backend proxies it,
// and since our API auth is a Bearer token (not a cookie), a plain <img src=...> can't carry
// that header, so this fetches the bytes via axios and hands back a local blob URL instead.
export const getMessageMediaBlobUrl = async (messageId: string): Promise<string> => {
  const res = await api.get(`/whatsapp-messages/${messageId}/media`, { responseType: 'blob' });
  return URL.createObjectURL(res.data as Blob);
};
