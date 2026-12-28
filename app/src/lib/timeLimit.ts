/** L210.1: every request ends. Pure, so Vitest runs it in node. */
export const REQUEST_MS = 30_000;
/** Uploads and PDF or Excel downloads. */
export const TRANSFER_MS = 120_000;

/** Runs `run` with an abort signal; after `ms` the signal fires and the call rejects, even if `run` ignores it. */
export async function withTimeLimit<T>(ms: number, run: (signal: AbortSignal) => Promise<T>): Promise<T> {
  const controller = new AbortController();
  let timer: ReturnType<typeof setTimeout> | undefined;
  const expired = new Promise<never>((_resolve, reject) => {
    timer = setTimeout(() => {
      controller.abort();
      reject(new Error('timeout'));
    }, ms);
  });
  try {
    return await Promise.race([run(controller.signal), expired]);
  } finally {
    clearTimeout(timer);
  }
}
