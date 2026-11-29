/** WordPress's media library (wp_enqueue_media() on the Workbench tab), for the pictures the Workbench picks or uploads. */
interface MediaFrame { on: (ev: string, fn: () => void) => void; open: () => void; state: () => { get: (k: string) => { first: () => { toJSON: () => { id: number; url: string; sizes?: Record<string, { url: string }> } } } } }
type WpMedia = (o: Record<string, unknown>) => MediaFrame;
const wpMedia = (): WpMedia | null => ((window as unknown as { wp?: { media?: WpMedia } }).wp?.media) ?? null;

/** WordPress's media library, for one image (or several), resolving with what was chosen. */
export function pickImages(title: string, button: string, multiple: boolean): Promise<{ id: number; url: string }[]> {
  const media = wpMedia();
  if (!media) return Promise.reject(new Error("The media library isn’t loaded on this page. Reload it and try again."));
  return new Promise((resolve) => {
    const frame = media({ title, button: { text: button }, library: { type: "image" }, multiple });
    frame.on("select", () => {
      const sel = frame.state().get("selection") as unknown as { toJSON: () => { id: number; url: string; sizes?: Record<string, { url: string }> }[] };
      resolve(sel.toJSON().map((a) => ({ id: a.id, url: a.sizes?.thumbnail?.url ?? a.sizes?.medium?.url ?? a.url })));
    });
    frame.open();
  });
}
