# src/api.rs

- Repo · struct · L5-L9 — pub struct Repo
- NewPost · struct · L14-L18 — pub struct NewPost
- get_repo · function · L21-L34 — pub async fn get_repo(name: &str) -> anyhow::Result<Repo>
- create_post · function · L37-L47 — pub async fn create_post(post: &NewPost) -> anyhow::Result<serde_json::Value>
- report · function · L50-L65 — pub async fn report(repo: &str) -> anyhow::Result<()>
- tests · module · L68-L90 — mod tests
- fetches_a_repo · function · L72-L76 — async fn fetches_a_repo()
- posts_json · function · L79-L89 — async fn posts_json()
