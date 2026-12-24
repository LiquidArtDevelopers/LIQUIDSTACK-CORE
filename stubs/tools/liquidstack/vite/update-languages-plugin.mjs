import { execFileSync } from "node:child_process";

const SKIP_VALUES = new Set(["1", "true"]);

export const resolveLanguageUpdate = (file) => {
  const normalized = String(file ?? "").replace(/\\/g, "/");
  if (!normalized.toLowerCase().endsWith(".php")) {
    return null;
  }

  const lowerPath = normalized.toLowerCase();
  if (/(?:^|\/)app\/includes\//.test(lowerPath)) {
    return {
      file: normalized,
      slug: "global",
    };
  }

  if (!/(?:^|\/)app\/views\//.test(lowerPath)) {
    return null;
  }

  if (/(?:^|\/)app\/views\/showroom\//.test(lowerPath)) {
    return {
      file: normalized,
      // Los partials comparten el catálogo `templates`. El updater sigue los
      // requires literales del shell y recalcula el contrato completo.
      slug: "_showroom.php",
    };
  }

  const filename = normalized.split("/").pop() ?? "";
  if (filename.replace(/\.php$/i, "").replace(/^_+/, "") === "") {
    return null;
  }

  return {
    file: normalized,
    // El updater resuelve este nombre de vista contra routes/get.php. Así
    // `_showroom.php` puede hidratar `templates` en un consumidor y `showroom`
    // en un stack que conserve ese content, sin codificar aliases del proyecto.
    slug: filename,
  };
};

export const createUpdateLanguagesPlugin = (env = {}, options = {}) => {
  const skipFlag = String(env.LANG_SKIP_UPDATE ?? "").toLowerCase();
  const shouldSkipUpdate = SKIP_VALUES.has(skipFlag);
  const logger = options.logger ?? console;
  const runUpdate = options.runUpdate ?? ((slug, view) => {
    execFileSync(
      options.phpBinary ?? "php",
      [options.scriptPath ?? "App/tools/update-languages.php", slug,
        ...(view ? ["--view-file", view] : [])],
      {
        cwd: options.cwd ?? process.cwd(),
        stdio: "inherit",
      },
    );
  });

  return {
    name: "update-languages",
    handleHotUpdate({ file }) {
      const update = resolveLanguageUpdate(file);
      if (!update) {
        return;
      }

      if (shouldSkipUpdate) {
        logger.log(
          `[update-languages] Omitido para ${update.file}: LANG_SKIP_UPDATE está activo`,
        );
        return;
      }

      // El nombre por sí solo no distingue dos parciales homónimos. El
      // actualizador conoce las rutas y los includes literales de cada vista.
      const view = update.file.match(/(?:^|\/)app\/views\/(.+)$/i)?.[1];
      if (view && !/^showroom\//i.test(view)) {
        runUpdate(update.slug, view);
      } else {
        runUpdate(update.slug);
      }
    },
  };
};

export default createUpdateLanguagesPlugin;
