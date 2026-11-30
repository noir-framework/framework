// Every commit says what (header: type(scope): subject) and why (the body). commitlint checks the form;
// the body must give the reason: the problem, the cause or the decision, not a list of files.
module.exports = {
  extends: ['@commitlint/config-conventional'],
  rules: {
    'body-empty': [2, 'never'],
    'body-min-length': [2, 'always', 30],
  },
};
