import { appUrl, session } from './api';
import { applyBranding, setTextOverrides } from './customizationRuntime';

async function publicCustomization(organizationId?: string): Promise<any> {
  const query = organizationId ? `?organization_id=${encodeURIComponent(organizationId)}` : '';
  const response = await fetch(`${appUrl('/api/public/customization')}${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
  if (!response.ok) throw new Error('Customization settings could not be loaded.');
  return response.json();
}

export async function refreshCustomization(): Promise<void> {
  const current = session();
  try {
    const payload = current.organizationId
      ? await publicCustomization(current.organizationId)
      : await publicCustomization();
    applyBranding(payload.branding || {});
    setTextOverrides(payload.text_overrides || {});
  } catch {
    // Keep the application usable when customization storage is unavailable.
  }
}

export function notifyCustomizationContextChanged(): void {
  if (typeof window !== 'undefined') window.dispatchEvent(new Event('schoolyar:customization-context-changed'));
}
