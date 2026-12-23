use serde::{Deserialize, Serialize};

// The JSON fields you want to read. Any field you leave out is ignored.
#[derive(Debug, Deserialize)]
pub struct Repo {
    pub full_name: String,
    pub stargazers_count: u64,
    pub description: Option<String>, // Option = the field might be null
}

// The JSON you want to send.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")] // user_id -> "userId" in the JSON
pub struct NewPost {
    pub title: String,
    pub body: String,
    pub user_id: u32,
}

/// GET a repo from the GitHub API and parse it into `Repo`.
pub async fn get_repo(name: &str) -> anyhow::Result<Repo> {
    let client = reqwest::Client::builder()
        .user_agent("rust-server-monitor") // GitHub rejects requests without a User-Agent
        .build()?;

    let repo = client
        .get(format!("https://api.github.com/repos/{name}"))
        .send()
        .await?
        .error_for_status()? // turn 404/500 into an Err
        .json::<Repo>()
        .await?;
    Ok(repo)
}

/// POST a `NewPost` as JSON and return whatever the server sends back.
pub async fn create_post(post: &NewPost) -> anyhow::Result<serde_json::Value> {
    let res = reqwest::Client::new()
        .post("https://jsonplaceholder.typicode.com/posts")
        .json(post)
        .send()
        .await?
        .error_for_status()?
        .json()
        .await?;
    Ok(res)
}

/// Run both requests and print the results (used by `cargo run -- api`).
pub async fn report(repo: &str) -> anyhow::Result<()> {
    let r = get_repo(repo).await?;
    println!("{} ★{}", r.full_name, r.stargazers_count);
    if let Some(d) = r.description {
        println!("  {d}");
    }

    let post = NewPost {
        title: "hello".into(),
        body: "from rust".into(),
        user_id: 1,
    };
    let res = create_post(&post).await?;
    println!("POST response: {res}");
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn fetches_a_repo() {
        let repo = get_repo("rust-lang/rust").await.unwrap();
        println!("{repo:?}");
        assert_eq!(repo.full_name, "rust-lang/rust");
    }

    #[tokio::test]
    async fn posts_json() {
        let post = NewPost {
            title: "hello".into(),
            body: "from rust".into(),
            user_id: 1,
        };
        let res = create_post(&post).await.unwrap();
        println!("{res}");
        assert_eq!(res["title"], "hello");
        assert_eq!(res["userId"], 1);
    }
}
