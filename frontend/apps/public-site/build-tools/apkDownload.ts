import { createReadStream } from "node:fs";
import { readFile, stat } from "node:fs/promises";
import { resolve } from "node:path";
import { fileURLToPath } from "node:url";
import type { Connect, Plugin, ResolvedConfig } from "vite";

const route = "/downloads/GymPark.apk";
const repositoryRoot = fileURLToPath(new URL("../../../../", import.meta.url));
const localApk = resolve(
  repositoryRoot,
  "android/webview/build/outputs/apk/debug/GymPark-debug-reseau-actuel.apk",
);
const headers = {
  "Content-Type": "application/vnd.android.package-archive",
  "Content-Disposition": 'attachment; filename="GymPark.apk"',
  "Cache-Control": "no-cache",
  "X-Content-Type-Options": "nosniff",
  "Accept-Ranges": "bytes",
};

function serve(file: string): Connect.NextHandleFunction {
  return (request, response, next) => {
    if (request.url?.split("?", 1)[0] !== route) return next();
    if (request.method !== "GET" && request.method !== "HEAD") {
      response.writeHead(405, { Allow: "GET, HEAD" });
      response.end();
      return;
    }
    void stat(file)
      .then((info) => {
        if (!info.isFile() || info.size === 0) throw new Error("Missing APK");
        let start = 0,
          end = info.size - 1;
        const range = request.headers.range;
        if (range) {
          const match = /^bytes=(\d*)-(\d*)$/.exec(range);
          if (match && (match[1] || match[2])) {
            start = match[1]
              ? Number(match[1])
              : Math.max(0, info.size - Number(match[2]));
            end = match[1] && match[2] ? Math.min(Number(match[2]), end) : end;
          } else start = -1;
          if (
            !Number.isSafeInteger(start) ||
            !Number.isSafeInteger(end) ||
            start < 0 ||
            start > end ||
            start >= info.size
          ) {
            response.writeHead(416, {
              ...headers,
              "Content-Range": `bytes */${info.size}`,
              "Content-Length": "0",
            });
            response.end();
            return;
          }
        }
        response.writeHead(range ? 206 : 200, {
          ...headers,
          "Content-Length": String(end - start + 1),
          ...(range
            ? { "Content-Range": `bytes ${start}-${end}/${info.size}` }
            : {}),
        });
        if (request.method === "HEAD") {
          response.end();
          return;
        }
        const stream = createReadStream(file, { start, end });
        response.on("close", () => stream.destroy());
        stream.on("error", (error) => response.destroy(error));
        stream.pipe(response);
      })
      .catch(() => {
        if (!response.headersSent) {
          response.writeHead(404, {
            "Content-Type": "text/plain; charset=utf-8",
            "Cache-Control": "no-store",
          });
          response.end(
            request.method === "HEAD"
              ? undefined
              : "Le fichier APK est indisponible.",
          );
        }
      });
  };
}

/** Native artefacts are served unchanged; this plugin never builds or signs an APK. */
export function apkDownload(): Plugin {
  let config: ResolvedConfig;
  const selectedApk = process.env.GYMPARK_APK_FILE
    ? resolve(repositoryRoot, process.env.GYMPARK_APK_FILE)
    : undefined;
  return {
    name: "gympark-apk-download",
    configResolved(resolved) {
      config = resolved;
    },
    configureServer(server) {
      server.middlewares.use(serve(selectedApk || localApk));
    },
    configurePreviewServer(server) {
      server.middlewares.use(
        serve(
          resolve(config.root, config.build.outDir, "downloads/GymPark.apk"),
        ),
      );
    },
    async generateBundle() {
      // Production must select its signed release deliberately, never silently ship the LAN Debug APK.
      if (!selectedApk) {
        this.warn(
          "APK not packaged: set GYMPARK_APK_FILE to the signed APK when preparing a deployment.",
        );
        return;
      }
      const source = await readFile(selectedApk);
      if (source[0] !== 0x50 || source[1] !== 0x4b)
        throw new Error("GYMPARK_APK_FILE must reference an APK archive");
      this.emitFile({
        type: "asset",
        fileName: "downloads/GymPark.apk",
        source,
      });
    },
  };
}
