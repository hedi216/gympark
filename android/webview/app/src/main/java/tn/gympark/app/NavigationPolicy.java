package tn.gympark.app;

import java.net.URI;

/** Navigation confinement only; authentication and permissions stay on the server. */
public final class NavigationPolicy {
    public enum Destination { APP, LOGIN, EXTERNAL, BLOCKED }
    private final URI origin;
    private final boolean debug;
    public NavigationPolicy(String startUrl, boolean debug) {
        this.origin = URI.create(startUrl);
        this.debug = debug;
        if (!"https".equals(origin.getScheme()) && !(debug && "http".equals(origin.getScheme())))
            throw new IllegalArgumentException("HTTPS required outside Debug");
        if (origin.getHost() == null || origin.getUserInfo() != null) throw new IllegalArgumentException("Invalid app URL");
    }
    private int port(URI uri) { return uri.getPort() == -1 ? ("https".equals(uri.getScheme()) ? 443 : 80) : uri.getPort(); }
    public Destination classify(String url) {
        try {
            URI uri = origin.resolve(url).normalize();
            String scheme = uri.getScheme();
            if ("mailto".equals(scheme) || "tel".equals(scheme) || "whatsapp".equals(scheme)) return Destination.EXTERNAL;
            if (!"https".equals(scheme) && !(debug && "http".equals(scheme))) return Destination.BLOCKED;
            if (uri.getUserInfo() != null) return Destination.BLOCKED;
            if (!origin.getHost().equalsIgnoreCase(uri.getHost()) || !origin.getScheme().equals(scheme) || port(origin) != port(uri))
                return Destination.EXTERNAL;
            String path = uri.getPath();
            if (path != null && (path.contains("/../") || path.contains("/./") || path.endsWith("/..") || path.endsWith("/."))) return Destination.BLOCKED;
            if (path == null || path.equals("") || path.equals("/")) return Destination.LOGIN;
            if (path.equals("/connexion") || path.equals("/changer-mot-de-passe") || path.equals("/mot-de-passe-oublie") ||
                path.equals("/espace-membre") || path.startsWith("/espace-membre/") || path.equals("/equipe") || path.startsWith("/equipe/"))
                return Destination.APP;
            return Destination.EXTERNAL;
        } catch (Exception ignored) { return Destination.BLOCKED; }
    }
    public String loginUrl() { return origin.resolve("/connexion").toString(); }
    public static boolean isHome(String url) {
        try { String p = URI.create(url).getPath(); return p.equals("/connexion") || p.equals("/equipe") || p.equals("/espace-membre") || p.equals("/changer-mot-de-passe"); }
        catch (Exception ignored) { return true; }
    }
}
